<?php

namespace Depoto;

use DateTime;
use Depoto\Exception\AuthenticationException;
use Depoto\Exception\ErrorException;
use Depoto\Exception\RateLimitException;
use Depoto\Exception\ServerException;
use Depoto\GraphQL\MutationBuilder;
use Depoto\GraphQL\QueryBuilder;
use Exception;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Log\LoggerInterface;
use Psr\SimpleCache\CacheInterface;

class Client
{
    protected string $clientId = '';
    protected string $clientSecret = '';
    protected string $baseUrl = 'https://server1.depoto.cz.tomatomstage.cz';
    protected string $username;
    protected string $password;
    protected ClientInterface $httpClient;
    protected RequestFactoryInterface $requestFactory;
    protected StreamFactoryInterface $streamFactory;
    protected CacheInterface $cache;
    protected LoggerInterface $logger;
    protected RequestInterface $lastRequest;
    protected ResponseInterface $lastResponse;
    protected int $rateLimitRetries = 2;
    protected int $maxRateLimitWait = 5;

    public function __construct(ClientInterface $httpClient,
                                RequestFactoryInterface $requestFactory,
                                StreamFactoryInterface $streamFactory,
                                CacheInterface $cache,
                                LoggerInterface $logger)
    {
        $this->httpClient = $httpClient;
        $this->requestFactory = $requestFactory;
        $this->streamFactory = $streamFactory;
        $this->cache = $cache;
        $this->logger = $logger;
    }

    public function setUsername(string $username): self
    {
        $this->username = $username;
        return $this;
    }

    public function getUsername(): string
    {
        return $this->username;
    }

    public function setPassword(string $password): self
    {
        $this->password = $password;
        return $this;
    }

    public function getPassword(): string
    {
        return $this->password;
    }

    public function setBaseUrl(string $baseUrl): self
    {
        $this->baseUrl = $baseUrl;
        return $this;
    }

    public function getBaseUrl(): string
    {
        return $this->baseUrl;
    }

    /**
     * OAuth client_id issued by Depoto for your application. Required together with setClientSecret(), there is no default.
     */
    public function setClientId(string $clientId): self
    {
        $this->clientId = $clientId;
        return $this;
    }

    public function getClientId(): string
    {
        return $this->clientId;
    }

    public function setClientSecret(string $clientSecret): self
    {
        $this->clientSecret = $clientSecret;
        return $this;
    }

    public function getClientSecret(): string
    {
        return $this->clientSecret;
    }

    /**
     * Called before any request is sent and regardless of a cached access token, so that missing credentials
     * show up right away and not only after the cached token expires.
     *
     * @throws \LogicException
     */
    protected function assertClientCredentials(): void
    {
        if($this->clientId === '' || $this->clientSecret === '') {
            throw new \LogicException('Depoto OAuth client_id and client_secret are not set. '
                .'The library has no default ones, request your own at dev@depoto.cz and pass them to setClientId() and setClientSecret().');
        }
    }

    /**
     * How many times one call()/batchCall() resends a GraphQL request that Depoto server rejected with 429 Too Many Requests
     * at admission (see sendRateLimitedGraphqlRequest()). 0 disables automatic retry, the 429 is then thrown as RateLimitException at once.
     * Retries also need setMaxRateLimitWait() of at least 1: the shortest wait before a retry is 1 s, so 0 means no automatic retry either.
     */
    public function setRateLimitRetries(int $rateLimitRetries): self
    {
        $this->rateLimitRetries = max(0, $rateLimitRetries);
        return $this;
    }

    public function getRateLimitRetries(): int
    {
        return $this->rateLimitRetries;
    }

    /**
     * Longest Retry-After in seconds the client waits for before a retry. A 429 asking for a longer wait
     * is thrown as RateLimitException at once, so the caller can postpone the work instead of blocking.
     * A random jitter of up to 1 s (getRateLimitJitter()) is added to the wait and not counted against this limit.
     * 0 means never wait, i.e. no automatic retry: the shortest wait is 1 s (a missing or zero Retry-After counts as 1 s).
     */
    public function setMaxRateLimitWait(int $maxRateLimitWait): self
    {
        $this->maxRateLimitWait = max(0, $maxRateLimitWait);
        return $this;
    }

    public function getMaxRateLimitWait(): int
    {
        return $this->maxRateLimitWait;
    }

    /**
     * Always read from cache, so the token sent is the same one isAuthenticated() checks,
     * including a token renewed by another client sharing the cache.
     */
    protected function getAccessToken(): ?string
    {
        return $this->getOAuthData()['access_token'] ?? null;
    }

    public function mutation(string $method, array $arguments, array $body): array
    {
        return $this->call('mutation', $method, $arguments, $body);
    }

    public function query(string $method, array $arguments, array $body): array
    {
        return $this->call('query', $method, $arguments, $body);
    }

    public function batchMutation(array $operations, bool $throwOnOperationErrors = false): array
    {
        return $this->batchCall('mutation', $operations, $throwOnOperationErrors);
    }

    public function batchQuery(array $operations, bool $throwOnOperationErrors = false): array
    {
        return $this->batchCall('query', $operations, $throwOnOperationErrors);
    }

    /**
     * @throws ClientExceptionInterface
     * @throws ErrorException
     * @throws AuthenticationException
     * @throws RateLimitException
     * @throws ServerException
     * @throws \LogicException when client_id or client_secret is not set
     */
    public function call(string $type, string $method, array $arguments, array $body): array
    {
        $this->assertClientCredentials();

        if(!$this->isAuthenticated()) {
            $this->authenticate();
        }

        if(isset($body['data']) && !in_array('errors', $body)) {
            $body[] = 'errors';
        }

        $arguments = $this->encode($arguments);

        $builder = $type == "mutation" ? new MutationBuilder() : new QueryBuilder();
        $readyQuery = $builder
            ->name($method)
            ->arguments($arguments)
            ->body($body)
            ->build();

        $url = $this->getEndpointUri('/graphql');
        $body = json_encode(['query' => $readyQuery]);

        $this->logger->debug('GQLRequest: '.$readyQuery, [$url]);
        $this->sendGraphqlRequest($url, $body);
        $responseBody = (string)$this->lastResponse->getBody();
        $this->logger->debug('GQLResponse: '.$responseBody, [$url]);
        $statusCode = $this->lastResponse->getStatusCode();

        if($statusCode >= 200 && $statusCode < 400) {
            $res = json_decode($responseBody, true);
            $res = $this->decode($res);
            if(isset($res['error']) || isset($res['errors']) || !empty($res['data'][$method]['errors'])) {
                $this->logger->warning('GQLError: '.$responseBody, [$url, $body]);
                throw new ErrorException($this->lastRequest, $this->lastResponse, $statusCode);
            }
            elseif(isset($res['data'][$method])) {
                return $res['data'][$method];
            }
            else {
                return $res;
            }
        }

        throw $this->createGraphqlStatusException($statusCode, $responseBody, $url, $body);
    }

    /**
     * @throws ClientExceptionInterface
     * @throws ErrorException
     * @throws AuthenticationException
     * @throws RateLimitException
     * @throws ServerException
     * @throws \LogicException when client_id or client_secret is not set
     */
    public function batchCall(string $type, array $operations, bool $throwOnOperationErrors = false): array
    {
        $this->assertClientCredentials();

        if(!$this->isAuthenticated()) {
            $this->authenticate();
        }

        $readyQuery = $this->buildBatchGraphqlDocument($type, $operations);
        $url = $this->getEndpointUri('/graphql');
        $body = json_encode(['query' => $readyQuery]);

        $this->logger->debug('GQLBatchRequest: '.$readyQuery, [$url]);
        $this->sendGraphqlRequest($url, $body);
        $responseBody = (string)$this->lastResponse->getBody();
        $this->logger->debug('GQLBatchResponse: '.$responseBody, [$url]);
        $statusCode = $this->lastResponse->getStatusCode();

        if($statusCode >= 200 && $statusCode < 400) {
            $res = json_decode($responseBody, true);
            $res = $this->decode($res);
            if(isset($res['error']) || isset($res['errors'])) {
                $this->logger->warning('GQLBatchError: '.$responseBody, [$url, $body]);
                throw new ErrorException($this->lastRequest, $this->lastResponse, $statusCode);
            }

            $data = $res['data'] ?? [];
            if($throwOnOperationErrors) {
                foreach($data as $alias => $operationResponse) {
                    if(!empty($operationResponse['errors'])) {
                        $this->logger->warning('GQLBatchOperationError: '.$responseBody, [$url, $body, $alias]);
                        throw new ErrorException($this->lastRequest, $this->lastResponse, $statusCode);
                    }
                }
            }

            return $data;
        }

        throw $this->createGraphqlStatusException($statusCode, $responseBody, $url, $body);
    }

    /**
     * Logs a GraphQL response with status outside 200-399 and returns the exception for it, shared by call() and batchCall():
     * 400-403 AuthenticationException, 429 RateLimitException (both logged as warning), other ServerException (logged as error).
     *
     * @return AuthenticationException|RateLimitException|ServerException
     */
    protected function createGraphqlStatusException(int $statusCode, string $responseBody, string $url, string $body): \Depoto\Exception\Exception
    {
        if($statusCode >= 400 && $statusCode <= 403) {
            $this->logger->warning($statusCode.': '.$responseBody, [$url, $body]);
            return new AuthenticationException($this->lastRequest, $this->lastResponse, $statusCode);
        }
        elseif($statusCode == 429) {
            $this->logger->warning($statusCode.': '.$responseBody, [$url, $body]);
            return new RateLimitException($this->lastRequest, $this->lastResponse, $statusCode);
        }
        else {
            $this->logger->error($statusCode.': '.$responseBody, [$url, $body]);
            return new ServerException($this->lastRequest, $this->lastResponse, $statusCode);
        }
    }

    /**
     * Sends GraphQL request with current access token. When the OAuth server rejects the token
     * (e.g. it expired or server clocks differ), a new token is obtained and the request is retried once.
     * The request is safe to retry then, because it was refused before being processed.
     * Other 401 responses are returned as they are.
     * Both sends resend Depoto server's 429 admission rejection, at most getRateLimitRetries() times in total,
     * see sendRateLimitedGraphqlRequest().
     *
     * @throws ClientExceptionInterface
     * @throws RateLimitException when the token endpoint answers re-authentication with 429
     */
    protected function sendGraphqlRequest(string $url, string $body): ResponseInterface
    {
        $rateLimitRetriesLeft = $this->rateLimitRetries;
        $accessToken = $this->sendRateLimitedGraphqlRequest($url, $body, $rateLimitRetriesLeft);

        if(!$this->isAccessTokenRejected($this->lastResponse)) {
            return $this->lastResponse;
        }

        $rejectedRequest = $this->lastRequest;
        $rejectedResponse = $this->lastResponse;

        // Another client sharing the cache may have renewed the token already
        if($this->getAccessToken() === $accessToken) {
            $this->logger->info('401: access token rejected, re-authenticating and retrying request', [$url]);
            try {
                $this->authenticate();
            }
            catch(AuthenticationException|ServerException $e) {
                if($e instanceof RateLimitException) {
                    // A temporary refusal, not a failed authentication: the caller can send the request again later
                    throw $e;
                }

                // Caller reports the rejected GraphQL request, not the failed token request
                $this->lastRequest = $rejectedRequest;
                $this->lastResponse = $rejectedResponse;
                return $this->lastResponse;
            }
        }
        else {
            $this->logger->info('401: access token rejected, retrying request with token renewed in cache', [$url]);
        }

        $this->sendRateLimitedGraphqlRequest($url, $body, $rateLimitRetriesLeft);

        return $this->lastResponse;
    }

    /**
     * Sends GraphQL request and, while it is answered with 429 Too Many Requests and $retriesLeft allows,
     * waits for Retry-After seconds plus a random jitter (getRateLimitJitter()) and sends it again. A 429 asking for a longer wait
     * than getMaxRateLimitWait() is not retried. Each retry rebuilds the request with the access token currently in cache.
     *
     * Only Depoto server's admission rejection is resent, see isRateLimitAdmissionRejection(). Resending it is safe,
     * mutations included: Depoto server applies its rate limits at admission, before the request is executed,
     * so a request it answered with 429 was not processed at all. Any other 429 (a proxy or load balancer in front
     * of the server, an unknown body) gives no such guarantee, so it is not resent and the caller gets RateLimitException.
     *
     * Returns the access token sent in the last request, stores the request and response in lastRequest and lastResponse.
     *
     * @throws ClientExceptionInterface
     */
    protected function sendRateLimitedGraphqlRequest(string $url, string $body, int &$retriesLeft): ?string
    {
        while(true) {
            $accessToken = $this->getAccessToken();
            $this->lastRequest = $this->createGraphqlRequest($url, $body, $accessToken);
            $this->lastResponse = $this->httpClient->sendRequest($this->lastRequest);

            if($this->lastResponse->getStatusCode() != 429 || $retriesLeft <= 0) {
                return $accessToken;
            }

            if(!$this->isRateLimitAdmissionRejection($this->lastResponse)) {
                $this->logger->info('429: rate limited, response is not Depoto server admission rejection, not retrying request',
                    ['status' => 429, 'url' => $url]);
                return $accessToken;
            }

            $wait = RateLimitException::parseRetryAfter($this->lastResponse);
            if(!$wait) {
                $wait = 1;
            }

            if($wait > $this->maxRateLimitWait) {
                $this->logger->info('429: rate limited, Retry-After exceeds maximum wait, not retrying request',
                    ['status' => 429, 'wait' => $wait, 'maxWait' => $this->maxRateLimitWait, 'url' => $url]);
                return $accessToken;
            }

            $retriesLeft--;
            $attempt = $this->rateLimitRetries - $retriesLeft;
            $jitter = $this->getRateLimitJitter();
            $this->logger->info('429: rate limited, retrying request after Retry-After',
                ['status' => 429, 'wait' => $wait, 'jitter' => $jitter, 'attempt' => $attempt, 'url' => $url]);
            $this->pause($wait * 1000 + $jitter);
        }
    }

    /**
     * Depoto server's rejection at admission, before any resolver runs: 429 with JSON body
     * {"errors": [{"message": "...", "code": "RATE_LIMITED"}]}. Only such a response is known to be safe to resend.
     */
    protected function isRateLimitAdmissionRejection(ResponseInterface $response): bool
    {
        if($response->getStatusCode() != 429) {
            return false;
        }

        $res = json_decode((string)$response->getBody(), true);
        $errors = is_array($res) ? ($res['errors'] ?? null) : null;
        if(!is_array($errors)) {
            return false;
        }

        foreach($errors as $error) {
            if(is_array($error) && ($error['code'] ?? null) === 'RATE_LIMITED') {
                return true;
            }
        }

        return false;
    }

    /**
     * Random milliseconds (0 to 1000) added to the Retry-After wait, so that workers refused at the same moment
     * do not all send their requests again in the same second. Tests override it to get a fixed value.
     */
    protected function getRateLimitJitter(): int
    {
        return mt_rand(0, 1000);
    }

    /**
     * Waits the given milliseconds before a rate limited request is sent again. Tests override it to avoid sleeping.
     * A signal can end usleep() early, so the wait continues until the deadline is reached.
     * The deadline is measured on the monotonic clock, so a change of the system time does not shorten or extend it.
     */
    protected function pause(int $milliseconds): void
    {
        $deadline = $this->getMonotonicNanoseconds() + $milliseconds * 1000000;

        while(($remaining = $deadline - $this->getMonotonicNanoseconds()) > 0) {
            // Steps of at most 0.5 s, usleep() of 1 s or more is not portable
            $this->sleepMicroseconds((int)min(ceil($remaining / 1000), 500000));
        }
    }

    /**
     * Current value of the monotonic clock in nanoseconds, used by pause(). Tests override it with a fake clock.
     */
    protected function getMonotonicNanoseconds(): int
    {
        return hrtime(true);
    }

    /**
     * Sleeps at most the given microseconds; a signal can end the sleep early. Used by pause(), tests override it.
     */
    protected function sleepMicroseconds(int $microseconds): void
    {
        usleep($microseconds);
    }

    /**
     * Token rejected by server: 401 with error invalid_token (RFC 6750) or invalid_grant (FOSOAuthServerBundle)
     * sent in JSON body or in WWW-Authenticate Bearer header, or Depoto server's answer to an expired or unknown token.
     */
    protected function isAccessTokenRejected(ResponseInterface $response): bool
    {
        if($response->getStatusCode() != 401) {
            return false;
        }

        $res = json_decode((string)$response->getBody(), true);
        $error = is_array($res) ? ($res['error'] ?? null) : null;

        if(!$error && preg_match('/^Bearer\b.*\berror="([^"]*)"/i', $response->getHeaderLine('WWW-Authenticate'), $matches)) {
            $error = $matches[1];
        }

        if(in_array($error, ['invalid_token', 'invalid_grant'], true)) {
            return true;
        }

        // Depoto server answers an expired or unknown token with a bare JSON {"message": "An authentication exception occurred."}.
        // Only this exact message is matched, so a 401 with any other message is not retried.
        return is_array($res) && ($res['message'] ?? null) === 'An authentication exception occurred.';
    }

    protected function createGraphqlRequest(string $url, string $body, ?string $accessToken): RequestInterface
    {
        return $this->requestFactory->createRequest('POST', $url)
            ->withHeader('Content-Type', 'application/json; charset=utf-8')
            ->withHeader('Accept', 'application/json')
            ->withHeader('Accept-Encoding', '*')
            ->withHeader('Authorization', 'Bearer ' . $accessToken)
            ->withBody($this->streamFactory->createStream($body));
    }

    protected function buildBatchGraphqlDocument(string $type, array $operations): string
    {
        if(!in_array($type, ['query', 'mutation'])) {
            throw new \InvalidArgumentException('Batch GraphQL type must be query or mutation.');
        }

        if(empty($operations)) {
            throw new \InvalidArgumentException('At least one batch operation is required.');
        }

        $fields = [];
        foreach($operations as $alias => $operation) {
            if(!is_array($operation)) {
                throw new \InvalidArgumentException('Each batch operation must be an array.');
            }

            if(is_int($alias)) {
                $alias = $operation['alias'] ?? null;
            }

            if(!is_string($alias) || !$this->isValidGraphqlName($alias)) {
                throw new \InvalidArgumentException('Each batch operation alias must be a valid GraphQL name.');
            }

            $method = $operation['method'] ?? null;
            if(!is_string($method) || !$this->isValidGraphqlName($method)) {
                throw new \InvalidArgumentException("Batch operation '{$alias}' has invalid method name.");
            }

            $arguments = $operation['arguments'] ?? [];
            $body = $operation['body'] ?? [];
            if(!is_array($arguments) || !is_array($body)) {
                throw new \InvalidArgumentException("Batch operation '{$alias}' arguments and body must be arrays.");
            }

            if(isset($body['data']) && !in_array('errors', $body)) {
                $body[] = 'errors';
            }

            $fields[] = sprintf(
                '%s: %s%s%s',
                $alias,
                $method,
                $this->buildGraphqlArgumentsString($arguments),
                $this->buildGraphqlBodyString($body)
            );
        }

        return sprintf("%s {\n%s\n}", $type, implode("\n", $fields));
    }

    protected function buildGraphqlArgumentsString(array $arguments): string
    {
        if(empty($arguments)) {
            return '';
        }

        $encodedArguments = $this->encode($arguments);
        $argumentKeys = [];
        $enumValues = [];
        $this->collectGraphqlArgumentMetadata($encodedArguments, $argumentKeys, $enumValues);

        $args = json_encode($encodedArguments, JSON_UNESCAPED_UNICODE);
        $args = sprintf('(%s)', substr($args, 1, strlen($args) - 2));

        foreach($argumentKeys as $argumentKey) {
            $args = str_replace(sprintf('"%s":', $argumentKey), sprintf('%s:', $argumentKey), $args);
        }

        foreach($enumValues as $enumValue) {
            $args = str_replace(sprintf('"%s"', $enumValue), $enumValue, $args);
        }

        return $args;
    }

    protected function collectGraphqlArgumentMetadata(array $arguments, array &$argumentKeys, array &$enumValues): void
    {
        foreach($arguments as $argumentName => $argumentValue) {
            if(is_string($argumentName) && !is_numeric($argumentName)) {
                $argumentKeys[$argumentName] = $argumentName;
            }

            if(is_array($argumentValue)) {
                $this->collectGraphqlArgumentMetadata($argumentValue, $argumentKeys, $enumValues);
            }
            elseif(is_string($argumentValue) && $argumentValue === strtoupper($argumentValue) && strpos($argumentValue, 'ENUM_') !== false) {
                $enumValues[$argumentValue] = $argumentValue;
            }
        }
    }

    protected function buildGraphqlBodyString(array $body): string
    {
        if(empty($body)) {
            return '';
        }

        $bodyString = " {\n";
        $this->appendGraphqlBodyFields($body, $bodyString);
        $bodyString .= "}\n";

        return $bodyString;
    }

    protected function appendGraphqlBodyFields(array $fields, string &$bodyString): void
    {
        foreach($fields as $key => $field) {
            if(is_int($key)) {
                $bodyString .= $field . "\n";
            }
            elseif(is_string($key) && is_array($field)) {
                $bodyString .= $key . " {\n";
                $this->appendGraphqlBodyFields($field, $bodyString);
                $bodyString .= "}\n";
            }
        }
    }

    protected function isValidGraphqlName(string $name): bool
    {
        return preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name) === 1;
    }

    /**
     * @throws ClientExceptionInterface
     * @throws AuthenticationException
     * @throws RateLimitException
     * @throws ServerException
     * @throws \LogicException when client_id or client_secret is not set
     * @throws Exception
     */
    public function authenticate($grantType = 'password'): self
    {
        $this->assertClientCredentials();

        $vars = [
            'client_id' => $this->clientId,
            'client_secret' => $this->clientSecret,
            'grant_type' => $grantType,
        ];

        if($grantType == 'password') {
            $vars['username'] = $this->username;
            $vars['password'] = $this->password;
        }
        elseif($grantType == 'refresh_token') {
            $vars['refresh_token'] = $this->getOAuthData()['refresh_token'];
        }

        $body = http_build_query($vars);
        // Credentials and tokens never reach the log
        $loggedBody = $this->redactTokenRequestBody($vars);
        $url = $this->getEndpointUri('/oauth/v2/token');
        $this->lastRequest = $this->requestFactory->createRequest('POST', $url)
            ->withHeader('Accept-Encoding', '*')
            ->withHeader('Content-Type', 'application/x-www-form-urlencoded; charset=utf-8')
            ->withBody($this->streamFactory->createStream($body));

        $this->logger->debug('OAuthRequest: '.$loggedBody, [$url]);
        $this->lastResponse = $this->httpClient->sendRequest($this->lastRequest);
        $responseBody = (string)$this->lastResponse->getBody();
        $this->logger->debug('OAuthResponse: '.$this->redactTokenResponseBody($responseBody), [$url]);
        $statusCode = $this->lastResponse->getStatusCode();

        if($statusCode >= 200 && $statusCode < 400) {
            $res = json_decode($responseBody, true);
            $this->setOAuthData($res);
        }
        elseif($statusCode >= 400 && $statusCode <= 403) {
            $res = json_decode($responseBody, true);
            if($grantType == 'password' && $res['error'] == 'invalid_token') { // The access token expired
                $this->authenticate('refresh_token');
            }
            else {
                $this->logger->warning($statusCode.': '.$responseBody, [$url, $loggedBody]);
                throw new AuthenticationException($this->lastRequest, $this->lastResponse, $statusCode);
            }
        }
        elseif($statusCode == 429) {
            // Token request is not retried automatically
            $this->logger->warning($statusCode.': '.$responseBody, [$url]);
            throw new RateLimitException($this->lastRequest, $this->lastResponse, $statusCode);
        }
        else {
            $this->logger->error($statusCode.': '.$responseBody, [$url, $loggedBody]);
            throw new ServerException($this->lastRequest, $this->lastResponse, $statusCode);
        }

        return $this;
    }

    /**
     * Token request body for the log: client_secret, password and refresh_token are replaced with ***.
     */
    protected function redactTokenRequestBody(array $vars): string
    {
        foreach(['client_secret', 'password', 'refresh_token'] as $key) {
            if(array_key_exists($key, $vars)) {
                $vars[$key] = '***';
            }
        }

        return urldecode(http_build_query($vars));
    }

    /**
     * Token response body for the log: issued access_token and refresh_token are replaced with ***.
     */
    protected function redactTokenResponseBody(string $responseBody): string
    {
        $res = json_decode($responseBody, true);
        if(!is_array($res)) {
            return $responseBody;
        }

        $redacted = false;
        foreach(['access_token', 'refresh_token'] as $key) {
            if(array_key_exists($key, $res)) {
                $res[$key] = '***';
                $redacted = true;
            }
        }

        return $redacted ? json_encode($res) : $responseBody;
    }

    protected function setOAuthData(array $data): void
    {
        $data['expires_time'] = $data['expires_in'] + time();
        $this->cache->set($this->getOAuthDataCacheKey(), $data);
    }

    protected function getOAuthData()
    {
        return $this->cache->get($this->getOAuthDataCacheKey());
    }

    /**
     * Includes client_id, a token issued to another OAuth client must not be used (and its refresh_token could not be).
     */
    protected function getOAuthDataCacheKey(): string
    {
        return 'depoto-oauth-'.md5($this->clientId.'|'.$this->username);
    }

    public function isAuthenticated(): bool
    {
        $oauthData = $this->getOAuthData();
        if(!$oauthData) {
            return false;
        }

        // Consider token expired 100 s before its real expiration so it's refreshed in time
        if($oauthData['access_token'] && $oauthData['expires_time'] - 100 > time()) {
            return true;
        }

        return false;
    }

    protected function getEndpointUri(string $string): string
    {
        return $this->baseUrl.$string;
    }

    public function getLastRequest(): RequestInterface
    {
        return $this->lastRequest;
    }

    protected function getLastResponse(): ResponseInterface
    {
        return $this->lastResponse;
    }

    public static function encode($data)
    {
        if(is_array($data)) {
            foreach($data as $k => $d) {
                if(in_array($k, ['pkcs12', 'base64Data'])) {
                    continue;
                }
                if(is_bool($d)) {
                    continue;
                }
                if(is_object($d)) {
                    continue;
                }
                if(is_array($d)) {
                    $data[$k] = self::encode($d);
                }
                else {
                    $data[$k] = urlencode($d);
                }
            }
        }
        else {
            $data = urlencode($data);
        }

        return $data;
    }

    public static function decode($data)
    {
        if(is_array($data)) {
            foreach($data as $k => $d) {
                if(in_array($k, ['pkcs12', 'base64Data'])) {
                    continue;
                }
                if (is_null($d)) {
                    continue;
                }
                if(is_bool($d)) {
                    continue;
                }
                if(is_object($d)) {
                    continue;
                }
                if(is_array($d)) {
                    $data[$k] = self::decode($d);
                }
                else {
                    $data[$k] = urldecode($d);
                }
            }
        }
        else {
            $data = urldecode($data);
        }

        return $data;
    }
}
