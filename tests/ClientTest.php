<?php

use Depoto\Client;
use Depoto\ClientFactory;
use Depoto\Exception\AuthenticationException;
use Depoto\Exception\ErrorException;
use Depoto\Exception\RateLimitException;
use Depoto\Exception\ServerException;
use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Psr\SimpleCache\CacheInterface;

class ClientTest extends TestCase
{
    private function getBatchTestClient(RecordingHttpClient $httpClient, InMemoryCache $cache, bool $authenticated = true,
                                        string $clientClass = Client::class, ?LoggerInterface $logger = null): Client
    {
        $psr17Factory = new Psr17Factory();
        $username = 'unit@example.com';

        if($authenticated) {
            $cache->set($this->getOAuthCacheKey($username), [
                'access_token' => 'test-token',
                'refresh_token' => 'test-refresh-token',
                'expires_time' => time() + 3600,
            ]);
        }

        $depotoClient = new $clientClass($httpClient, $psr17Factory, $psr17Factory, $cache, $logger ?? new NullLogger());
        $depotoClient
            ->setBaseUrl('https://example.test')
            ->setClientId('unit-client-id')
            ->setClientSecret('unit-client-secret')
            ->setUsername($username)
            ->setPassword('unused');

        return $depotoClient;
    }

    private function getOAuthCacheKey(string $username, string $clientId = 'unit-client-id'): string
    {
        return 'depoto-oauth-'.md5($clientId.'|'.$username);
    }

    public function testFailedAuthentication(): void
    {
        $httpClient = new RecordingHttpClient([
            $this->createJsonResponse(400, ['error' => 'invalid_grant', 'error_description' => 'Invalid username and password combination']),
        ]);
        $client = $this->getBatchTestClient($httpClient, new InMemoryCache(), false);

        try {
            $client->authenticate();
            $this->fail('AuthenticationException was not thrown.');
        }
        catch(AuthenticationException $e) {
            $this->assertSame(400, $e->getCode());
            $this->assertSame(['Invalid username and password combination'], $e->getErrors());
            $this->assertFalse($client->isAuthenticated());
        }
    }

    public function testSuccessAuthentication(): void
    {
        $httpClient = new RecordingHttpClient([
            $this->createJsonResponse(200, ['access_token' => 'new-token', 'refresh_token' => 'new-refresh-token', 'expires_in' => 43200]),
        ]);
        $client = $this->getBatchTestClient($httpClient, new InMemoryCache(), false);
        $this->assertFalse($client->isAuthenticated());

        $client->authenticate();

        $this->assertTrue($client->isAuthenticated());
        $this->assertCount(1, $httpClient->requests);
    }

    public function testRefreshTokenAuthentication(): void
    {
        $httpClient = new RecordingHttpClient([
            $this->createJsonResponse(200, ['access_token' => 'first-token', 'refresh_token' => 'first-refresh-token', 'expires_in' => 43200]),
            $this->createJsonResponse(200, ['access_token' => 'second-token', 'refresh_token' => 'second-refresh-token', 'expires_in' => 43200]),
        ]);
        $cache = new InMemoryCache();
        $client = $this->getBatchTestClient($httpClient, $cache, false);

        $client->authenticate()->authenticate('refresh_token');

        $this->assertTrue($client->isAuthenticated());
        $this->assertSame('second-token', $cache->get($this->getOAuthCacheKey($client->getUsername()))['access_token']);
        $this->assertCount(2, $httpClient->requests);
        parse_str((string)$httpClient->requests[1]->getBody(), $vars);
        $this->assertSame([
            'client_id' => 'unit-client-id',
            'client_secret' => 'unit-client-secret',
            'grant_type' => 'refresh_token',
            'refresh_token' => 'first-refresh-token',
        ], $vars);
    }

    public function testQueryProducts(): void
    {
        $httpClient = new RecordingHttpClient([
            $this->createJsonResponse(200, ['data' => ['products' => ['items' => [['id' => '1', 'name' => 'Product']]]]]),
        ]);

        $products = $this->getBatchTestClient($httpClient, new InMemoryCache())->query('products',
            ['filters' => ['fulltext' => '']],
            ['items' => ['id', 'name']]);

        $this->assertSame(['items' => [['id' => '1', 'name' => 'Product']]], $products);
        $this->assertSame('https://example.test/graphql', (string)$httpClient->requests[0]->getUri());
    }

    public function testMutationCreateProduct(): void
    {
        $name = 'Test+ěščřžýáíé=';
        $httpClient = new RecordingHttpClient([
            // Returns the name exactly as it was sent
            function(RequestInterface $request): ResponseInterface {
                $query = json_decode((string)$request->getBody(), true)['query'];
                $this->assertSame(1, preg_match('/name:\s*"([^"]*)"/', $query, $matches), $query);

                return $this->createJsonResponse(200, ['data' => ['createProduct' => ['data' => ['id' => '1', 'name' => $matches[1]], 'errors' => []]]]);
            },
        ]);

        $product = $this->getBatchTestClient($httpClient, new InMemoryCache())->mutation('createProduct',
            ['name' => $name],
            ['data' => ['id', 'name']]);

        $this->assertSame(['id' => '1', 'name' => $name], $product['data']);
        $this->assertStringContainsString(urlencode($name), (string)$httpClient->requests[0]->getBody());
    }

    public function testBatchQueryBuildsGraphqlRequestDocument(): void
    {
        $psr17Factory = new Psr17Factory();
        $httpClient = new RecordingHttpClient([
            $psr17Factory->createResponse(200)->withBody($psr17Factory->createStream(json_encode([
                'data' => [
                    'firstProduct' => ['data' => ['id' => '1', 'name' => 'Product']],
                    'productList' => ['items' => [['id' => '2', 'name' => 'Another product']]],
                ],
            ]))),
        ]);

        $result = $this->getBatchTestClient($httpClient, new InMemoryCache())->batchQuery([
            'firstProduct' => [
                'method' => 'product',
                'arguments' => [
                    'id' => 123,
                    'filters' => [
                        'type' => 'ENUM_ACTIVE',
                        'includeDeleted' => false,
                    ],
                ],
                'body' => [
                    'data' => [
                        'id',
                        'name',
                        'variants' => ['id', 'sku'],
                    ],
                ],
            ],
            'productList' => [
                'method' => 'products',
                'arguments' => [
                    'filters' => ['fulltext' => 'summer shirt'],
                ],
                'body' => [
                    'items' => ['id', 'name'],
                ],
            ],
        ]);

        $this->assertSame('Product', $result['firstProduct']['data']['name']);
        $this->assertCount(1, $httpClient->requests);

        $request = $httpClient->requests[0];
        $this->assertSame('POST', $request->getMethod());
        $this->assertSame('https://example.test/graphql', (string)$request->getUri());
        $this->assertSame('Bearer test-token', $request->getHeaderLine('Authorization'));

        $requestBody = json_decode((string)$request->getBody(), true);
        $this->assertIsArray($requestBody);
        $this->assertArrayHasKey('query', $requestBody);

        $query = $requestBody['query'];
        $this->assertStringContainsString('query {', $query);
        $this->assertStringContainsString('firstProduct: product(id:"123",filters:{type:ENUM_ACTIVE,includeDeleted:false})', $query);
        $this->assertStringContainsString('data {', $query);
        $this->assertStringContainsString('variants {', $query);
        $this->assertStringContainsString('errors', $query);
        $this->assertStringContainsString('productList: products(filters:{fulltext:"summer+shirt"})', $query);
        $this->assertStringContainsString('items {', $query);
    }

    public function testTokenIsNotAuthenticatedShortlyBeforeExpiration(): void
    {
        $cache = new InMemoryCache();
        $client = $this->getBatchTestClient(new RecordingHttpClient([]), $cache);
        $this->assertTrue($client->isAuthenticated());

        $cacheKey = $this->getOAuthCacheKey($client->getUsername());
        $cache->set($cacheKey, ['expires_time' => time() + 50] + $cache->get($cacheKey));
        $this->assertFalse($client->isAuthenticated());

        $cache->set($cacheKey, ['expires_time' => time() - 50] + $cache->get($cacheKey));
        $this->assertFalse($client->isAuthenticated());
    }

    public function testExpiringTokenIsRenewedAndUsedInSameInstance(): void
    {
        $cache = new InMemoryCache();
        $httpClient = new RecordingHttpClient([
            $this->createJsonResponse(200, ['data' => ['products' => ['items' => []]]]),
            $this->createJsonResponse(200, ['access_token' => 'new-token', 'refresh_token' => 'new-refresh-token', 'expires_in' => 43200]),
            $this->createJsonResponse(200, ['data' => ['products' => ['items' => []]]]),
        ]);
        $client = $this->getBatchTestClient($httpClient, $cache);

        $client->query('products', [], ['items' => ['id']]);

        $cacheKey = $this->getOAuthCacheKey($client->getUsername());
        $cache->set($cacheKey, ['expires_time' => time() + 50] + $cache->get($cacheKey));

        $client->query('products', [], ['items' => ['id']]);

        $this->assertCount(3, $httpClient->requests);
        $this->assertSame('Bearer test-token', $httpClient->requests[0]->getHeaderLine('Authorization'));
        $this->assertSame('https://example.test/oauth/v2/token', (string)$httpClient->requests[1]->getUri());
        $this->assertSame('Bearer new-token', $httpClient->requests[2]->getHeaderLine('Authorization'));
    }

    public function testRejectedTokenIsRenewedAndRequestRetriedOnce(): void
    {
        $httpClient = new RecordingHttpClient([
            // Real Depoto server response to an expired or unknown token
            $this->createJsonResponse(401, ['message' => 'An authentication exception occurred.']),
            $this->createJsonResponse(200, ['access_token' => 'new-token', 'refresh_token' => 'new-refresh-token', 'expires_in' => 43200]),
            $this->createJsonResponse(200, ['data' => ['products' => ['items' => [['id' => '1']]]]]),
        ]);

        $result = $this->getBatchTestClient($httpClient, new InMemoryCache())
            ->query('products', [], ['items' => ['id']]);

        $this->assertSame([['id' => '1']], $result['items']);
        $this->assertCount(3, $httpClient->requests);
        $this->assertSame('Bearer test-token', $httpClient->requests[0]->getHeaderLine('Authorization'));
        $this->assertSame('https://example.test/oauth/v2/token', (string)$httpClient->requests[1]->getUri());
        $this->assertSame('Bearer new-token', $httpClient->requests[2]->getHeaderLine('Authorization'));
        $this->assertSame((string)$httpClient->requests[0]->getBody(), (string)$httpClient->requests[2]->getBody());
    }

    public function testBatchCallThrowsAuthenticationExceptionWhenRetriedRequestIsRejected(): void
    {
        $httpClient = new RecordingHttpClient([
            $this->createJsonResponse(401, ['error' => 'invalid_grant']),
            $this->createJsonResponse(200, ['access_token' => 'new-token', 'refresh_token' => 'new-refresh-token', 'expires_in' => 43200]),
            $this->createJsonResponse(401, ['error' => 'invalid_grant']),
        ]);

        try {
            $this->getBatchTestClient($httpClient, new InMemoryCache())->batchQuery([
                'productList' => ['method' => 'products', 'body' => ['items' => ['id']]],
            ]);
            $this->fail('AuthenticationException was not thrown.');
        }
        catch(AuthenticationException $e) {
            $this->assertSame(401, $e->getCode());
            $this->assertCount(3, $httpClient->requests);
        }
    }

    public function testMutationIsNotRetriedWhenUnauthorizedResponseIsNotTokenRejection(): void
    {
        $psr17Factory = new Psr17Factory();
        $httpClient = new RecordingHttpClient([
            $psr17Factory->createResponse(401)
                ->withHeader('WWW-Authenticate', 'Basic realm="server-dev"')
                ->withBody($psr17Factory->createStream('<html>401 Authorization Required</html>')),
        ]);

        try {
            $this->getBatchTestClient($httpClient, new InMemoryCache())
                ->mutation('createProduct', ['name' => 'Product'], ['data' => ['id']]);
            $this->fail('AuthenticationException was not thrown.');
        }
        catch(AuthenticationException $e) {
            $this->assertSame(401, $e->getCode());
            $this->assertCount(1, $httpClient->requests);
        }
    }

    public function testMutationIsNotRetriedWhenUnauthorizedJsonResponseHasOtherMessage(): void
    {
        $httpClient = new RecordingHttpClient([
            $this->createJsonResponse(401, ['message' => 'Access denied.']),
        ]);

        try {
            $this->getBatchTestClient($httpClient, new InMemoryCache())
                ->mutation('createProduct', ['name' => 'Product'], ['data' => ['id']]);
            $this->fail('AuthenticationException was not thrown.');
        }
        catch(AuthenticationException $e) {
            $this->assertSame(401, $e->getCode());
            $this->assertCount(1, $httpClient->requests);
        }
    }

    public function testTokenRejectedInWwwAuthenticateHeaderIsRenewedAndRequestRetried(): void
    {
        $psr17Factory = new Psr17Factory();
        $httpClient = new RecordingHttpClient([
            $psr17Factory->createResponse(401)
                ->withHeader('WWW-Authenticate', 'Bearer realm="Service", error="invalid_token", error_description="The access token provided has expired."'),
            $this->createJsonResponse(200, ['access_token' => 'new-token', 'refresh_token' => 'new-refresh-token', 'expires_in' => 43200]),
            $this->createJsonResponse(200, ['data' => ['products' => ['items' => []]]]),
        ]);

        $this->getBatchTestClient($httpClient, new InMemoryCache())
            ->query('products', [], ['items' => ['id']]);

        $this->assertCount(3, $httpClient->requests);
        $this->assertSame('https://example.test/oauth/v2/token', (string)$httpClient->requests[1]->getUri());
        $this->assertSame('Bearer new-token', $httpClient->requests[2]->getHeaderLine('Authorization'));
    }

    public function testFailedReauthenticationThrowsExceptionForRejectedGraphqlRequest(): void
    {
        $httpClient = new RecordingHttpClient([
            $this->createJsonResponse(401, ['error' => 'invalid_grant', 'error_description' => 'The access token provided has expired.']),
            $this->createJsonResponse(400, ['error' => 'invalid_grant', 'error_description' => 'Invalid username and password combination']),
        ]);

        try {
            $this->getBatchTestClient($httpClient, new InMemoryCache())
                ->query('products', [], ['items' => ['id']]);
            $this->fail('AuthenticationException was not thrown.');
        }
        catch(AuthenticationException $e) {
            $this->assertSame(401, $e->getCode());
            $this->assertSame('https://example.test/graphql', (string)$e->getRequest()->getUri());
            $this->assertSame(401, $e->getResponse()->getStatusCode());
            $this->assertCount(2, $httpClient->requests);
        }
    }

    public function testTokenRenewedByAnotherClientIsUsedWithoutReauthenticating(): void
    {
        $cache = new InMemoryCache();
        $httpClient = new RecordingHttpClient([
            function() use ($cache, &$client) {
                $this->setCachedAccessToken($cache, $client, 'other-client-token');
                return $this->createJsonResponse(401, ['error' => 'invalid_grant', 'error_description' => 'The access token provided has expired.']);
            },
            $this->createJsonResponse(200, ['data' => ['products' => ['items' => []]]]),
        ]);
        $client = $this->getBatchTestClient($httpClient, $cache);

        $client->query('products', [], ['items' => ['id']]);

        $this->assertCount(2, $httpClient->requests);
        $this->assertSame('Bearer test-token', $httpClient->requests[0]->getHeaderLine('Authorization'));
        $this->assertSame('Bearer other-client-token', $httpClient->requests[1]->getHeaderLine('Authorization'));
    }

    public function testExistingInstanceSendsTokenRenewedByAnotherClient(): void
    {
        $cache = new InMemoryCache();
        $httpClient = new RecordingHttpClient([
            $this->createJsonResponse(200, ['data' => ['products' => ['items' => []]]]),
            $this->createJsonResponse(200, ['data' => ['products' => ['items' => []]]]),
        ]);
        $client = $this->getBatchTestClient($httpClient, $cache);

        $client->query('products', [], ['items' => ['id']]);
        $this->setCachedAccessToken($cache, $client, 'other-client-token');
        $client->query('products', [], ['items' => ['id']]);

        $this->assertCount(2, $httpClient->requests);
        $this->assertSame('Bearer test-token', $httpClient->requests[0]->getHeaderLine('Authorization'));
        $this->assertSame('Bearer other-client-token', $httpClient->requests[1]->getHeaderLine('Authorization'));
    }

    private function setCachedAccessToken(InMemoryCache $cache, Client $client, string $accessToken): void
    {
        $cacheKey = $this->getOAuthCacheKey($client->getUsername());
        $cache->set($cacheKey, ['access_token' => $accessToken, 'expires_time' => time() + 3600] + $cache->get($cacheKey));
    }

    private function createJsonResponse(int $statusCode, array $data): ResponseInterface
    {
        $psr17Factory = new Psr17Factory();

        return $psr17Factory->createResponse($statusCode)
            ->withBody($psr17Factory->createStream(json_encode($data)));
    }

    public function testBatchMutationCanThrowOnOperationErrors(): void
    {
        $psr17Factory = new Psr17Factory();
        $httpClient = new RecordingHttpClient([
            $psr17Factory->createResponse(200)->withBody($psr17Factory->createStream(json_encode([
                'data' => [
                    'createProduct' => [
                        'data' => null,
                        'errors' => ['Name is required'],
                    ],
                ],
            ]))),
        ]);

        $this->expectException(ErrorException::class);

        $this->getBatchTestClient($httpClient, new InMemoryCache())->batchMutation([
            'createProduct' => [
                'method' => 'createProduct',
                'arguments' => ['name' => ''],
                'body' => ['data' => ['id', 'name']],
            ],
        ], true);
    }

    private function getRateLimitTestClient(RecordingHttpClient $httpClient, ?InMemoryCache $cache = null, bool $authenticated = true,
                                            ?LoggerInterface $logger = null): PauseRecordingClient
    {
        /** @var PauseRecordingClient $client */
        $client = $this->getBatchTestClient($httpClient, $cache ?? new InMemoryCache(), $authenticated, PauseRecordingClient::class, $logger);

        return $client;
    }

    private function createRateLimitResponse(?string $retryAfter, string $message = 'Too many concurrent requests.'): ResponseInterface
    {
        $response = $this->createJsonResponse(429, ['errors' => [['message' => $message, 'code' => 'RATE_LIMITED']]]);

        return $retryAfter === null ? $response : $response->withHeader('Retry-After', $retryAfter);
    }

    private function createProductsResponse(): ResponseInterface
    {
        return $this->createJsonResponse(200, ['data' => ['products' => ['items' => [['id' => '1']]]]]);
    }

    public function testRateLimitConfigurationDefaultsAndSetters(): void
    {
        $client = $this->getBatchTestClient(new RecordingHttpClient([]), new InMemoryCache());

        $this->assertSame(2, $client->getRateLimitRetries());
        $this->assertSame(5, $client->getMaxRateLimitWait());

        $this->assertSame($client, $client->setRateLimitRetries(4)->setMaxRateLimitWait(30));
        $this->assertSame(4, $client->getRateLimitRetries());
        $this->assertSame(30, $client->getMaxRateLimitWait());

        $client->setRateLimitRetries(-3);
        $this->assertSame(0, $client->getRateLimitRetries());
    }

    public function testRateLimitedQueryIsRetriedAfterRetryAfter(): void
    {
        $logger = new RecordingLogger();
        $httpClient = new RecordingHttpClient([
            $this->createRateLimitResponse('3'),
            $this->createProductsResponse(),
        ]);
        $client = $this->getRateLimitTestClient($httpClient, null, true, $logger);

        $result = $client->query('products', ['filters' => ['fulltext' => 'secret search']], ['items' => ['id']]);

        $this->assertSame([['id' => '1']], $result['items']);
        $this->assertSame([3000], $client->pauses);
        $this->assertCount(2, $httpClient->requests);
        $this->assertSame('Bearer test-token', $httpClient->requests[0]->getHeaderLine('Authorization'));
        $this->assertSame('Bearer test-token', $httpClient->requests[1]->getHeaderLine('Authorization'));
        $this->assertNotSame('', (string)$httpClient->requests[1]->getBody());
        $this->assertSame((string)$httpClient->requests[0]->getBody(), (string)$httpClient->requests[1]->getBody());

        $retryLogs = $logger->recordsWithLevel('info');
        $this->assertCount(1, $retryLogs);
        $this->assertSame(429, $retryLogs[0]['context']['status']);
        $this->assertSame(3, $retryLogs[0]['context']['wait']);
        $this->assertSame(1, $retryLogs[0]['context']['attempt']);
        $this->assertSame('https://example.test/graphql', $retryLogs[0]['context']['url']);
        $serializedLog = json_encode($retryLogs);
        $this->assertStringNotContainsString('secret', $serializedLog);
        $this->assertStringNotContainsString('test-token', $serializedLog);
    }

    public function testRateLimitRetriesExhaustedThrowsRateLimitException(): void
    {
        $logger = new RecordingLogger();
        $httpClient = new RecordingHttpClient([
            $this->createRateLimitResponse('1'),
            $this->createRateLimitResponse('1'),
            $this->createRateLimitResponse('1'),
        ]);
        $client = $this->getRateLimitTestClient($httpClient, null, true, $logger);

        try {
            $client->query('products', [], ['items' => ['id']]);
            $this->fail('RateLimitException was not thrown.');
        }
        catch(RateLimitException $e) {
            $this->assertInstanceOf(ServerException::class, $e);
            $this->assertSame(429, $e->getCode());
            $this->assertSame(1, $e->getRetryAfter());
            $this->assertSame(429, $e->getResponse()->getStatusCode());
            $this->assertSame('https://example.test/graphql', (string)$e->getRequest()->getUri());
            $this->assertStringContainsString('Too many concurrent requests.', $e->getMessage());
            $this->assertSame([1000, 1000], $client->pauses);
            $this->assertCount(3, $httpClient->requests);
            $this->assertCount(1, $logger->recordsWithLevel('warning'));
            $this->assertCount(0, $logger->recordsWithLevel('error'));
        }
    }

    public function testRetryAfterAboveMaxWaitThrowsImmediately(): void
    {
        $httpClient = new RecordingHttpClient([
            $this->createRateLimitResponse('120', 'API time budget exceeded.'),
        ]);
        $client = $this->getRateLimitTestClient($httpClient);

        try {
            $client->query('products', [], ['items' => ['id']]);
            $this->fail('RateLimitException was not thrown.');
        }
        catch(RateLimitException $e) {
            $this->assertSame(120, $e->getRetryAfter());
            $this->assertStringContainsString('API time budget exceeded.', $e->getMessage());
            $this->assertSame([], $client->pauses);
            $this->assertCount(1, $httpClient->requests);
        }
    }

    public function testRetryAfterUpToRaisedMaxWaitIsWaited(): void
    {
        $httpClient = new RecordingHttpClient([
            $this->createRateLimitResponse('120'),
            $this->createProductsResponse(),
        ]);
        $client = $this->getRateLimitTestClient($httpClient);
        $client->setMaxRateLimitWait(120);

        $client->query('products', [], ['items' => ['id']]);

        $this->assertSame([120000], $client->pauses);
        $this->assertCount(2, $httpClient->requests);
    }

    public function testJitterIsAddedToRetryAfter(): void
    {
        $logger = new RecordingLogger();
        $httpClient = new RecordingHttpClient([
            $this->createRateLimitResponse('3'),
            $this->createRateLimitResponse(null),
            $this->createProductsResponse(),
        ]);
        $client = $this->getRateLimitTestClient($httpClient, null, true, $logger);
        $client->jitter = 250;

        $client->query('products', [], ['items' => ['id']]);

        $this->assertSame([3250, 1250], $client->pauses);
        $retryLogs = $logger->recordsWithLevel('info');
        $this->assertCount(2, $retryLogs);
        $this->assertSame(3, $retryLogs[0]['context']['wait']);
        $this->assertSame(250, $retryLogs[0]['context']['jitter']);
    }

    public function testMaxWaitIsComparedWithRetryAfterWithoutJitter(): void
    {
        $httpClient = new RecordingHttpClient([
            $this->createRateLimitResponse('5'),
            $this->createProductsResponse(),
        ]);
        $client = $this->getRateLimitTestClient($httpClient);
        $client->jitter = 1000;

        $client->query('products', [], ['items' => ['id']]);

        $this->assertSame(5, $client->getMaxRateLimitWait());
        $this->assertSame([6000], $client->pauses);
        $this->assertCount(2, $httpClient->requests);
    }

    public function testDefaultJitterIsUpToOneSecond(): void
    {
        $client = $this->getBatchTestClient(new RecordingHttpClient([]), new InMemoryCache(), true, WaitExposingClient::class);

        $jitters = [];
        for($i = 0; $i < 200; $i++) {
            $jitter = $client->callGetRateLimitJitter();
            $this->assertGreaterThanOrEqual(0, $jitter);
            $this->assertLessThanOrEqual(1000, $jitter);
            $jitters[$jitter] = true;
        }

        // 200 draws from 1001 values: all equal only with negligible probability
        $this->assertGreaterThan(1, count($jitters));
    }

    public function testZeroMaxWaitDisablesRetry(): void
    {
        $httpClient = new RecordingHttpClient([
            $this->createRateLimitResponse('1'),
        ]);
        $client = $this->getRateLimitTestClient($httpClient);
        $client->setMaxRateLimitWait(0);

        try {
            $client->query('products', [], ['items' => ['id']]);
            $this->fail('RateLimitException was not thrown.');
        }
        catch(RateLimitException $e) {
            $this->assertSame(0, $client->getMaxRateLimitWait());
            $this->assertSame([], $client->pauses);
            $this->assertCount(1, $httpClient->requests);
        }
    }

    public function testPauseWaitsGivenMilliseconds(): void
    {
        $client = $this->getBatchTestClient(new RecordingHttpClient([]), new InMemoryCache(), true, WaitExposingClient::class);

        $start = microtime(true);
        $client->callPause(150);
        $elapsed = microtime(true) - $start;

        $this->assertGreaterThanOrEqual(0.15, $elapsed);
        $this->assertLessThan(1.15, $elapsed);

        $start = microtime(true);
        $client->callPause(0);
        $this->assertLessThan(0.1, microtime(true) - $start);
    }

    public function testPauseSleepsAgainUntilDeadlineWhenSleepEndsEarly(): void
    {
        foreach([1, 7, 499, 500, 501, 1000, 1500, 120000, 301000] as $milliseconds) {
            $client = $this->getBatchTestClient(new RecordingHttpClient([]), new InMemoryCache(), true, FakeClockClient::class);
            $start = $client->now;

            $client->callPause($milliseconds);

            $elapsed = $client->now - $start;
            $this->assertGreaterThanOrEqual($milliseconds * 1000000, $elapsed, $milliseconds.' ms');
            // A sleep cut short is followed by another one, but the wait does not overshoot the deadline
            $this->assertLessThan($milliseconds * 1000000 + 1000000, $elapsed, $milliseconds.' ms');
            $this->assertGreaterThan(1, count($client->sleeps), $milliseconds.' ms');
            foreach($client->sleeps as $microseconds) {
                $this->assertGreaterThan(0, $microseconds);
                $this->assertLessThanOrEqual(500000, $microseconds);
            }
        }

        foreach([0, -1, -1000] as $milliseconds) {
            $client = $this->getBatchTestClient(new RecordingHttpClient([]), new InMemoryCache(), true, FakeClockClient::class);
            $client->callPause($milliseconds);
            $this->assertSame([], $client->sleeps, $milliseconds.' ms');
        }
    }

    public function testPauseWaitsUntilDeadlineWhenInterruptedBySignal(): void
    {
        if(!function_exists('pcntl_signal') || !function_exists('pcntl_async_signals') || !function_exists('pcntl_alarm')) {
            $this->markTestSkipped('ext-pcntl is required to interrupt the wait by a signal.');
        }

        $client = $this->getBatchTestClient(new RecordingHttpClient([]), new InMemoryCache(), true, WaitExposingClient::class);
        $signals = 0;
        $asyncSignals = pcntl_async_signals(true);
        pcntl_signal(SIGALRM, function() use (&$signals) {
            $signals++;
        });

        try {
            pcntl_alarm(1);
            $start = microtime(true);
            $client->callPause(1500);
            $elapsed = microtime(true) - $start;
        }
        finally {
            pcntl_alarm(0);
            pcntl_signal(SIGALRM, SIG_DFL);
            pcntl_async_signals($asyncSignals);
        }

        $this->assertSame(1, $signals);
        $this->assertGreaterThanOrEqual(1.5, $elapsed);
    }

    public function testRateLimitRetriesCanBeDisabled(): void
    {
        $httpClient = new RecordingHttpClient([
            $this->createRateLimitResponse('1'),
        ]);
        $client = $this->getRateLimitTestClient($httpClient);
        $client->setRateLimitRetries(0);

        try {
            $client->query('products', [], ['items' => ['id']]);
            $this->fail('RateLimitException was not thrown.');
        }
        catch(RateLimitException $e) {
            $this->assertSame(1, $e->getRetryAfter());
            $this->assertSame([], $client->pauses);
            $this->assertCount(1, $httpClient->requests);
        }
    }

    public function testMissingRetryAfterWaitsOneSecond(): void
    {
        $httpClient = new RecordingHttpClient([
            $this->createRateLimitResponse(null),
            $this->createRateLimitResponse('0'),
            $this->createRateLimitResponse('soon'),
        ]);
        $client = $this->getRateLimitTestClient($httpClient);

        try {
            $client->query('products', [], ['items' => ['id']]);
            $this->fail('RateLimitException was not thrown.');
        }
        catch(RateLimitException $e) {
            $this->assertNull($e->getRetryAfter());
            $this->assertSame([1000, 1000], $client->pauses);
            $this->assertCount(3, $httpClient->requests);
        }
    }

    public function testHttpDateRetryAfterIsWaitedUntilThatDate(): void
    {
        $httpClient = new RecordingHttpClient([
            $this->createRateLimitResponse(gmdate('D, d M Y H:i:s \G\M\T', time() + 3)),
            $this->createProductsResponse(),
        ]);
        $client = $this->getRateLimitTestClient($httpClient);

        $client->query('products', [], ['items' => ['id']]);

        $this->assertCount(1, $client->pauses);
        // The second may tick between creating the header and parsing it
        $this->assertGreaterThanOrEqual(2000, $client->pauses[0]);
        $this->assertLessThanOrEqual(3000, $client->pauses[0]);
        $this->assertCount(2, $httpClient->requests);
    }

    public function testRetryAfterHeaderParsing(): void
    {
        $now = gmmktime(7, 28, 0, 10, 21, 2015); // Wed, 21 Oct 2015 07:28:00 GMT
        $psr17Factory = new Psr17Factory();
        $parse = function(?string $retryAfter) use ($psr17Factory, $now): ?int {
            $response = $psr17Factory->createResponse(429);
            if($retryAfter !== null) {
                $response = $response->withHeader('Retry-After', $retryAfter);
            }
            return RateLimitException::parseRetryAfter($response, $now);
        };

        $this->assertSame(0, $parse('0'));
        $this->assertSame(120, $parse('120'));
        $this->assertSame(7, $parse(' 7 '));
        $this->assertSame(90, $parse('Wed, 21 Oct 2015 07:29:30 GMT'));
        $this->assertSame(90, $parse('Wednesday, 21-Oct-15 07:29:30 GMT'));
        $this->assertSame(90, $parse('Wed Oct 21 07:29:30 2015'));
        $this->assertSame(0, $parse('Wed, 21 Oct 2015 07:00:00 GMT'));
        $this->assertSame(11 * 86400, $parse('Sun Nov  1 07:28:00 2015')); // asctime pads a 1-digit day with a space
        $this->assertSame(2147483647, $parse('99999999999999999999'));
        $this->assertNull($parse('Mon, 21 Oct 2015 07:29:30 GMT')); // weekday does not match the date
        $this->assertNull($parse('Monday, 21-Oct-15 07:29:30 GMT'));
        $this->assertNull($parse('Mon Oct 21 07:29:30 2015'));
        $this->assertNull($parse(null));
        $this->assertNull($parse(''));
        $this->assertNull($parse('-5'));
        $this->assertNull($parse('1.5'));
        $this->assertNull($parse('soon'));
        $this->assertNull($parse('tomorrow'));
        $this->assertNull($parse('Wed, 32 Oct 2015 07:29:30 GMT'));
    }

    public function testRateLimitedMutationIsRetried(): void
    {
        $httpClient = new RecordingHttpClient([
            $this->createRateLimitResponse('1'),
            $this->createJsonResponse(200, ['data' => ['createProduct' => ['data' => ['id' => '5']]]]),
        ]);
        $client = $this->getRateLimitTestClient($httpClient);

        $result = $client->mutation('createProduct', ['name' => 'Product'], ['data' => ['id']]);

        $this->assertSame('5', $result['data']['id']);
        $this->assertSame([1000], $client->pauses);
        $this->assertCount(2, $httpClient->requests);
        $this->assertStringContainsString('mutation', (string)$httpClient->requests[1]->getBody());
        $this->assertSame((string)$httpClient->requests[0]->getBody(), (string)$httpClient->requests[1]->getBody());
    }

    public function testRateLimitedBatchCallIsRetried(): void
    {
        $httpClient = new RecordingHttpClient([
            $this->createRateLimitResponse('2'),
            $this->createJsonResponse(200, ['data' => ['first' => ['data' => ['id' => '5']]]]),
        ]);
        $client = $this->getRateLimitTestClient($httpClient);

        $result = $client->batchMutation([
            'first' => ['method' => 'createProduct', 'arguments' => ['name' => 'Product'], 'body' => ['data' => ['id']]],
        ]);

        $this->assertSame('5', $result['first']['data']['id']);
        $this->assertSame([2000], $client->pauses);
        $this->assertCount(2, $httpClient->requests);
        $this->assertSame((string)$httpClient->requests[0]->getBody(), (string)$httpClient->requests[1]->getBody());
    }

    public function testRateLimitedBatchCallThrowsRateLimitException(): void
    {
        $httpClient = new RecordingHttpClient([
            $this->createRateLimitResponse('60'),
        ]);
        $client = $this->getRateLimitTestClient($httpClient);

        try {
            $client->batchQuery(['productList' => ['method' => 'products', 'body' => ['items' => ['id']]]]);
            $this->fail('RateLimitException was not thrown.');
        }
        catch(RateLimitException $e) {
            $this->assertSame(60, $e->getRetryAfter());
            $this->assertSame([], $client->pauses);
            $this->assertCount(1, $httpClient->requests);
        }
    }

    public function foreignRateLimitResponseProvider(): array
    {
        $psr17Factory = new Psr17Factory();
        $create = function(string $body) use ($psr17Factory): ResponseInterface {
            return $psr17Factory->createResponse(429)
                ->withHeader('Retry-After', '1')
                ->withBody($psr17Factory->createStream($body));
        };

        return [
            'empty body' => [$create('')],
            'html from proxy' => [$create('<html><body>429 Too Many Requests</body></html>')],
            'json without errors' => [$create(json_encode(['message' => 'Too many concurrent requests.']))],
            'errors without code' => [$create(json_encode(['errors' => [['message' => 'Too many concurrent requests.']]]))],
            'errors with other code' => [$create(json_encode(['errors' => [['message' => 'Slow down.', 'code' => 'THROTTLED']]]))],
            'errors as strings' => [$create(json_encode(['errors' => ['RATE_LIMITED']]))],
            'errors as object' => [$create(json_encode(['errors' => ['code' => 'RATE_LIMITED']]))],
            'errors as string' => [$create(json_encode(['errors' => 'RATE_LIMITED']))],
            'code in other case' => [$create(json_encode(['errors' => [['message' => 'Too many.', 'code' => 'rate_limited']]]))],
            'json scalar' => [$create(json_encode('RATE_LIMITED'))],
        ];
    }

    /**
     * @dataProvider foreignRateLimitResponseProvider
     */
    public function testRateLimitWithoutDepotoAdmissionRejectionIsNotRetried(ResponseInterface $response): void
    {
        $logger = new RecordingLogger();
        $httpClient = new RecordingHttpClient([$response, $this->createProductsResponse()]);
        $client = $this->getRateLimitTestClient($httpClient, null, true, $logger);

        try {
            $client->mutation('createProduct', ['name' => 'Product'], ['data' => ['id']]);
            $this->fail('RateLimitException was not thrown.');
        }
        catch(RateLimitException $e) {
            $this->assertSame(429, $e->getCode());
            $this->assertSame(1, $e->getRetryAfter());
            $this->assertSame([], $client->pauses);
            $this->assertCount(1, $httpClient->requests);
            $this->assertCount(1, $logger->recordsWithLevel('warning'));

            $infoLogs = $logger->recordsWithLevel('info');
            $this->assertCount(1, $infoLogs);
            $this->assertStringContainsString('not retrying', $infoLogs[0]['message']);
            $this->assertSame(429, $infoLogs[0]['context']['status']);
        }
    }

    public function testRateLimitedErrorAmongOtherErrorsIsRetried(): void
    {
        $httpClient = new RecordingHttpClient([
            $this->createJsonResponse(429, ['errors' => [
                'unexpected',
                ['message' => 'Something else.'],
                ['message' => 'API time budget exceeded.', 'code' => 'RATE_LIMITED'],
            ]])->withHeader('Retry-After', '2'),
            $this->createProductsResponse(),
        ]);
        $client = $this->getRateLimitTestClient($httpClient);

        $client->query('products', [], ['items' => ['id']]);

        $this->assertSame([2000], $client->pauses);
        $this->assertCount(2, $httpClient->requests);
    }

    public function testRejectedTokenFollowedByRateLimitIsRetriedWithNewToken(): void
    {
        $httpClient = new RecordingHttpClient([
            $this->createJsonResponse(401, ['message' => 'An authentication exception occurred.']),
            $this->createJsonResponse(200, ['access_token' => 'new-token', 'refresh_token' => 'new-refresh-token', 'expires_in' => 43200]),
            $this->createRateLimitResponse('2'),
            $this->createProductsResponse(),
        ]);
        $client = $this->getRateLimitTestClient($httpClient);

        $result = $client->query('products', [], ['items' => ['id']]);

        $this->assertSame([['id' => '1']], $result['items']);
        $this->assertSame([2000], $client->pauses);
        $this->assertCount(4, $httpClient->requests);
        $this->assertSame('https://example.test/oauth/v2/token', (string)$httpClient->requests[1]->getUri());
        $this->assertSame('Bearer new-token', $httpClient->requests[2]->getHeaderLine('Authorization'));
        $this->assertSame('Bearer new-token', $httpClient->requests[3]->getHeaderLine('Authorization'));
        $this->assertSame((string)$httpClient->requests[0]->getBody(), (string)$httpClient->requests[3]->getBody());
    }

    public function testRateLimitRetriesAreBoundedAcrossTokenRenewal(): void
    {
        $httpClient = new RecordingHttpClient([
            $this->createRateLimitResponse('1'),
            $this->createJsonResponse(401, ['error' => 'invalid_grant']),
            $this->createJsonResponse(200, ['access_token' => 'new-token', 'refresh_token' => 'new-refresh-token', 'expires_in' => 43200]),
            $this->createRateLimitResponse('1'),
            $this->createRateLimitResponse('1'),
        ]);
        $client = $this->getRateLimitTestClient($httpClient);

        try {
            $client->query('products', [], ['items' => ['id']]);
            $this->fail('RateLimitException was not thrown.');
        }
        catch(RateLimitException $e) {
            $this->assertSame([1000, 1000], $client->pauses);
            $this->assertCount(5, $httpClient->requests);
            $this->assertSame('Bearer test-token', $httpClient->requests[1]->getHeaderLine('Authorization'));
            $this->assertSame('Bearer new-token', $httpClient->requests[4]->getHeaderLine('Authorization'));
        }
    }

    public function testRetriedRequestUsesTokenRenewedInCacheMeanwhile(): void
    {
        $cache = new InMemoryCache();
        $httpClient = new RecordingHttpClient([
            function() use ($cache, &$client) {
                $this->setCachedAccessToken($cache, $client, 'other-client-token');
                return $this->createRateLimitResponse('1');
            },
            $this->createProductsResponse(),
        ]);
        $client = $this->getRateLimitTestClient($httpClient, $cache);

        $client->query('products', [], ['items' => ['id']]);

        $this->assertCount(2, $httpClient->requests);
        $this->assertSame('Bearer test-token', $httpClient->requests[0]->getHeaderLine('Authorization'));
        $this->assertSame('Bearer other-client-token', $httpClient->requests[1]->getHeaderLine('Authorization'));
    }

    public function testRateLimitedTokenRequestThrowsRateLimitException(): void
    {
        $httpClient = new RecordingHttpClient([
            $this->createRateLimitResponse('1'),
        ]);
        $client = $this->getRateLimitTestClient($httpClient, null, false);

        try {
            $client->authenticate();
            $this->fail('RateLimitException was not thrown.');
        }
        catch(RateLimitException $e) {
            $this->assertSame(429, $e->getCode());
            $this->assertSame(1, $e->getRetryAfter());
            $this->assertSame('https://example.test/oauth/v2/token', (string)$e->getRequest()->getUri());
            $this->assertSame([], $client->pauses);
            $this->assertCount(1, $httpClient->requests);
        }
    }

    public function testRateLimitedTokenRequestBeforeQueryThrowsRateLimitException(): void
    {
        $httpClient = new RecordingHttpClient([
            $this->createRateLimitResponse('1'),
        ]);
        $client = $this->getRateLimitTestClient($httpClient, null, false);

        $this->expectException(RateLimitException::class);

        $client->query('products', [], ['items' => ['id']]);
    }

    public function testRateLimitedReauthenticationThrowsRateLimitException(): void
    {
        $httpClient = new RecordingHttpClient([
            $this->createJsonResponse(401, ['error' => 'invalid_grant']),
            $this->createRateLimitResponse('30'),
        ]);
        $client = $this->getRateLimitTestClient($httpClient);

        try {
            $client->query('products', [], ['items' => ['id']]);
            $this->fail('RateLimitException was not thrown.');
        }
        catch(RateLimitException $e) {
            $this->assertSame(30, $e->getRetryAfter());
            $this->assertSame('https://example.test/oauth/v2/token', (string)$e->getRequest()->getUri());
            $this->assertSame([], $client->pauses);
            $this->assertCount(2, $httpClient->requests);
        }
    }

    public function testServerErrorIsNotRetried(): void
    {
        $logger = new RecordingLogger();
        $httpClient = new RecordingHttpClient([
            $this->createJsonResponse(503, ['message' => 'Service unavailable'])->withHeader('Retry-After', '1'),
        ]);
        $client = $this->getRateLimitTestClient($httpClient, null, true, $logger);

        try {
            $client->query('products', [], ['items' => ['id']]);
            $this->fail('ServerException was not thrown.');
        }
        catch(ServerException $e) {
            $this->assertNotInstanceOf(RateLimitException::class, $e);
            $this->assertSame(503, $e->getCode());
            $this->assertSame([], $client->pauses);
            $this->assertCount(1, $httpClient->requests);
            $this->assertCount(1, $logger->recordsWithLevel('error'));
        }
    }

    public function testClientErrorIsNotRetried(): void
    {
        $httpClient = new RecordingHttpClient([
            $this->createJsonResponse(400, ['message' => 'Bad request']),
        ]);
        $client = $this->getRateLimitTestClient($httpClient);

        try {
            $client->mutation('createProduct', ['name' => 'Product'], ['data' => ['id']]);
            $this->fail('AuthenticationException was not thrown.');
        }
        catch(AuthenticationException $e) {
            $this->assertSame(400, $e->getCode());
            $this->assertSame([], $client->pauses);
            $this->assertCount(1, $httpClient->requests);
        }
    }

    public function errorStatusProvider(): array
    {
        $cases = [];
        foreach(['call', 'batchCall'] as $method) {
            $cases[$method.', 400'] = [$method, 400, AuthenticationException::class, 'warning'];
            $cases[$method.', 403'] = [$method, 403, AuthenticationException::class, 'warning'];
            $cases[$method.', 429'] = [$method, 429, RateLimitException::class, 'warning'];
            $cases[$method.', 404'] = [$method, 404, ServerException::class, 'error'];
            $cases[$method.', 500'] = [$method, 500, ServerException::class, 'error'];
        }

        return $cases;
    }

    /**
     * @dataProvider errorStatusProvider
     */
    public function testErrorStatusIsThrownAndLogged(string $method, int $statusCode, string $exceptionClass, string $level): void
    {
        $logger = new RecordingLogger();
        $responseBody = json_encode(['errors' => [['message' => 'Refused.', 'code' => 'RATE_LIMITED']]]);
        $psr17Factory = new Psr17Factory();
        $httpClient = new RecordingHttpClient([
            $psr17Factory->createResponse($statusCode)->withBody($psr17Factory->createStream($responseBody)),
        ]);
        $client = $this->getRateLimitTestClient($httpClient, null, true, $logger);
        $client->setRateLimitRetries(0);

        try {
            if($method == 'call') {
                $client->query('products', [], ['items' => ['id']]);
            }
            else {
                $client->batchQuery(['productList' => ['method' => 'products', 'body' => ['items' => ['id']]]]);
            }
            $this->fail($exceptionClass.' was not thrown.');
        }
        catch(ServerException|AuthenticationException $e) {
            $this->assertSame($exceptionClass, get_class($e));
            $this->assertSame($statusCode, $e->getCode());
        }

        $records = array_values(array_filter($logger->records, function(array $record) {
            return $record['level'] !== 'debug';
        }));
        $this->assertCount(1, $records);
        $this->assertSame($level, $records[0]['level']);
        $this->assertSame($statusCode.': '.$responseBody, $records[0]['message']);
        $this->assertSame(['https://example.test/graphql', (string)$httpClient->requests[0]->getBody()], $records[0]['context']);
    }

    public function tokenResponseProvider(): array
    {
        return [
            'password grant, 200' => ['password', 200],
            'password grant, 400' => ['password', 400],
            'password grant, 500' => ['password', 500],
            'refresh_token grant, 200' => ['refresh_token', 200],
            'refresh_token grant, 400' => ['refresh_token', 400],
            'refresh_token grant, 500' => ['refresh_token', 500],
        ];
    }

    /**
     * @dataProvider tokenResponseProvider
     */
    public function testTokenEndpointLogsContainNoCredentials(string $grantType, int $statusCode): void
    {
        $cache = new InMemoryCache();
        $logger = new RecordingLogger();
        $responseData = [
            200 => ['access_token' => 'issued-access-token', 'refresh_token' => 'issued-refresh-token', 'expires_in' => 43200],
            400 => ['error' => 'invalid_grant', 'error_description' => 'Invalid username and password combination'],
            500 => ['message' => 'Internal server error'],
        ];
        $httpClient = new RecordingHttpClient([$this->createJsonResponse($statusCode, $responseData[$statusCode])]);
        $client = $this->getBatchTestClient($httpClient, $cache, false, Client::class, $logger);
        $client
            ->setClientSecret('client-secret-value')
            ->setPassword('password-value');
        $cache->set($this->getOAuthCacheKey($client->getUsername()), [
            'access_token' => 'old-access-token',
            'refresh_token' => 'stored-refresh-token',
            'expires_time' => time() - 10,
        ]);

        try {
            $client->authenticate($grantType);
            $this->assertSame(200, $statusCode);
        }
        catch(ServerException|AuthenticationException $e) {
            $this->assertNotSame(200, $statusCode);
        }

        $this->assertCount(1, $httpClient->requests);
        $requestBody = (string)$httpClient->requests[0]->getBody();
        $this->assertStringContainsString('client_secret=client-secret-value', $requestBody);

        $this->assertNotEmpty($logger->records);
        $serializedLog = json_encode($logger->records);
        foreach(['client-secret-value', 'password-value', 'stored-refresh-token', 'issued-access-token', 'issued-refresh-token'] as $secret) {
            $this->assertStringNotContainsString($secret, $serializedLog);
        }
        $this->assertStringContainsString('client_secret=***', $serializedLog);
        $this->assertStringContainsString('grant_type='.$grantType, $serializedLog);
        $this->assertStringContainsString('example.test\/oauth\/v2\/token', $serializedLog);
    }

    public function missingClientCredentialsProvider(): array
    {
        $credentials = [
            'no client_id' => ['', 'unit-client-secret'],
            'no client_secret' => ['unit-client-id', ''],
            'neither' => ['', ''],
        ];
        $calls = [
            'authenticate' => function(Client $client) { $client->authenticate(); },
            'query' => function(Client $client) { $client->query('products', [], ['items' => ['id']]); },
            'batchQuery' => function(Client $client) { $client->batchQuery(['products' => ['method' => 'products', 'body' => ['items' => ['id']]]]); },
        ];

        $data = [];
        foreach($credentials as $credentialsName => [$clientId, $clientSecret]) {
            foreach($calls as $callName => $call) {
                $data[$callName.', '.$credentialsName] = [$clientId, $clientSecret, $call];
            }
        }

        return $data;
    }

    /**
     * @dataProvider missingClientCredentialsProvider
     */
    public function testMissingClientCredentialsThrowBeforeAnyRequest(string $clientId, string $clientSecret, callable $call): void
    {
        $httpClient = new RecordingHttpClient([]);
        // A valid token in cache must not hide the missing credentials
        $client = $this->getBatchTestClient($httpClient, new InMemoryCache(), true);
        $client
            ->setClientId($clientId)
            ->setClientSecret($clientSecret);

        try {
            $call($client);
            $this->fail('LogicException was not thrown.');
        }
        catch(\LogicException $e) {
            $this->assertStringContainsString('client_id and client_secret are not set', $e->getMessage());
            $this->assertCount(0, $httpClient->requests);
        }
    }

    public function testNewClientHasNoDefaultClientCredentials(): void
    {
        $psr17Factory = new Psr17Factory();
        $client = new Client(new RecordingHttpClient([]), $psr17Factory, $psr17Factory, new InMemoryCache(), new NullLogger());

        $this->assertSame('', $client->getClientId());
        $this->assertSame('', $client->getClientSecret());
    }

    public function testTokenCachedForAnotherClientIdIsNotUsed(): void
    {
        $httpClient = new RecordingHttpClient([
            $this->createJsonResponse(200, ['access_token' => 'own-token', 'refresh_token' => 'refresh', 'expires_in' => 3600]),
            $this->createProductsResponse(),
        ]);
        $cache = new InMemoryCache();
        $client = $this->getBatchTestClient($httpClient, $cache);
        // Key used by 1.x, token issued to the default client_id removed in 2.0
        $cache->set('depoto-oauth-'.md5($client->getUsername()), [
            'access_token' => 'token-1x',
            'refresh_token' => 'refresh-1x',
            'expires_time' => time() + 3600,
        ]);
        $this->assertTrue($client->isAuthenticated());

        $client->setClientId('another-client-id');
        $this->assertFalse($client->isAuthenticated());
        $client->query('products', [], ['items' => ['id']]);

        $this->assertCount(2, $httpClient->requests);
        $this->assertStringContainsString('client_id=another-client-id', (string)$httpClient->requests[0]->getBody());
        $this->assertSame('Bearer own-token', $httpClient->requests[1]->getHeaderLine('Authorization'));
    }

    public function testFactoryClientAuthenticatesWithGivenClientCredentials(): void
    {
        $psr17Factory = new Psr17Factory();
        $httpClient = new RecordingHttpClient([
            $this->createJsonResponse(200, ['access_token' => 'token', 'refresh_token' => 'refresh', 'expires_in' => 3600]),
        ]);
        $factory = new ClientFactory($httpClient, $psr17Factory, $psr17Factory, new InMemoryCache(), new NullLogger());

        $factory->createClient('user', 'pass', 'my-client-id', 'my-client-secret', 'https://example.test')->authenticate();

        $this->assertSame('https://example.test/oauth/v2/token', (string)$httpClient->requests[0]->getUri());
        parse_str((string)$httpClient->requests[0]->getBody(), $vars);
        $this->assertSame([
            'client_id' => 'my-client-id',
            'client_secret' => 'my-client-secret',
            'grant_type' => 'password',
            'username' => 'user',
            'password' => 'pass',
        ], $vars);
    }

    public function testGraphqlErrorIsNotRetried(): void
    {
        $httpClient = new RecordingHttpClient([
            $this->createJsonResponse(200, ['errors' => [['message' => 'Too many concurrent requests.']]]),
        ]);
        $client = $this->getRateLimitTestClient($httpClient);

        try {
            $client->query('products', [], ['items' => ['id']]);
            $this->fail('ErrorException was not thrown.');
        }
        catch(ErrorException $e) {
            $this->assertSame(200, $e->getCode());
            $this->assertSame([], $client->pauses);
            $this->assertCount(1, $httpClient->requests);
        }
    }
}

class PauseRecordingClient extends Client
{
    /** @var int[] Requested waits in milliseconds */
    public array $pauses = [];

    /** Jitter in milliseconds added to each wait */
    public int $jitter = 0;

    protected function pause(int $milliseconds): void
    {
        $this->pauses[] = $milliseconds;
    }

    protected function getRateLimitJitter(): int
    {
        return $this->jitter;
    }
}

class WaitExposingClient extends Client
{
    public function callPause(int $milliseconds): void
    {
        $this->pause($milliseconds);
    }

    public function callGetRateLimitJitter(): int
    {
        return $this->getRateLimitJitter();
    }
}

/**
 * Fake monotonic clock whose every sleep is interrupted halfway, as by a signal, so pause() needs no real waiting.
 */
class FakeClockClient extends WaitExposingClient
{
    /** Fake monotonic clock in nanoseconds */
    public int $now = 1000000000;

    /** @var int[] Requested sleeps in microseconds */
    public array $sleeps = [];

    protected function getMonotonicNanoseconds(): int
    {
        return $this->now;
    }

    protected function sleepMicroseconds(int $microseconds): void
    {
        $this->sleeps[] = $microseconds;
        $this->now += max(1, intdiv($microseconds, 2)) * 1000;
    }
}

class RecordingLogger extends AbstractLogger
{
    public array $records = [];

    /**
     * Untyped $message and the void return type keep the declaration compatible with psr/log 1, 2 and 3.
     */
    public function log($level, $message, array $context = []): void
    {
        $this->records[] = ['level' => $level, 'message' => $message, 'context' => $context];
    }

    public function recordsWithLevel(string $level): array
    {
        return array_values(array_filter($this->records, function(array $record) use ($level) {
            return $record['level'] === $level;
        }));
    }
}

class RecordingHttpClient implements ClientInterface
{
    /** @var RequestInterface[] */
    public array $requests = [];

    /** @var ResponseInterface[]|callable[] Callable is invoked with the request and returns response */
    private array $responses;

    public function __construct(array $responses)
    {
        $this->responses = $responses;
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $this->requests[] = $request;
        $response = array_shift($this->responses);

        return is_callable($response) ? $response($request) : $response;
    }
}

class InMemoryCache implements CacheInterface
{
    private array $items = [];

    public function get($key, $default = null)
    {
        return $this->items[$key] ?? $default;
    }

    public function set($key, $value, $ttl = null)
    {
        $this->items[$key] = $value;

        return true;
    }

    public function delete($key)
    {
        unset($this->items[$key]);

        return true;
    }

    public function clear()
    {
        $this->items = [];

        return true;
    }

    public function getMultiple($keys, $default = null)
    {
        $values = [];
        foreach($keys as $key) {
            $values[$key] = $this->get($key, $default);
        }

        return $values;
    }

    public function setMultiple($values, $ttl = null)
    {
        foreach($values as $key => $value) {
            $this->set($key, $value, $ttl);
        }

        return true;
    }

    public function deleteMultiple($keys)
    {
        foreach($keys as $key) {
            $this->delete($key);
        }

        return true;
    }

    public function has($key)
    {
        return array_key_exists($key, $this->items);
    }
}
