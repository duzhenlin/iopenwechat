<?php

use Doctrine\Common\Cache\ArrayCache;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\ServerException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use IopenWechat\Basic\Basic;
use IopenWechat\Core\AbstractAPI;
use IopenWechat\Core\App;
use IopenWechat\Core\Collection;
use IopenWechat\Core\Exceptions\HttpException;
use IopenWechat\Core\Http;

class BasicTest extends PHPUnit_Framework_TestCase
{
    const APP_ID = 'wx-test-component';
    const APP_SECRET = 'test-only-component-secret';
    const ACCESS_TOKEN = 'test-only-component-token+/=&?';
    const VERIFY_TICKET = 'test-only-verify-ticket';
    const TOKEN_CACHE_KEY = 'sinre.IopenWechat.access_token.' . self::APP_ID;

    private $history = [];

    public function ipEndpoints()
    {
        return [
            'callback source IPs' => ['getCallbackIp', '/cgi-bin/getcallbackip'],
            'API destination IPs' => ['getApiDomainIp', '/cgi-bin/get_api_domain_ip'],
        ];
    }

    private function createApp(array $responses, $hasCachedToken = true)
    {
        $cache = new ArrayCache();
        $cache->save('sinre.openwechat.verifyticket.' . self::APP_ID, self::VERIFY_TICKET);
        if ($hasCachedToken) {
            $cache->save(self::TOKEN_CACHE_KEY, self::ACCESS_TOKEN);
        }
        $app = new App([
            'appid' => self::APP_ID,
            'appsecret' => self::APP_SECRET,
            'cache' => $cache,
        ]);

        $this->history = [];
        $mock = new MockHandler($responses);
        $http = new Http();
        $http->addMiddleware(Middleware::history($this->history));
        // 仅替换网络出口，实际 GET 参数编码、响应解析和错误处理仍走 SDK 公共链路。
        $http->addMiddleware(function (callable $handler) use ($mock) {
            return $mock;
        });

        // 同时覆盖凭据获取和 IP 查询的传输，测试中不允许访问真实微信服务。
        $httpProperty = new ReflectionProperty(AbstractAPI::class, '_http');
        $httpProperty->setAccessible(true);
        $httpProperty->setValue($app->access_token, $http);
        $httpProperty->setValue($app->basic, $http);

        return $app;
    }

    private function assertIpRequest($index, $path)
    {
        $request = $this->history[$index]['request'];
        $this->assertSame('GET', $request->getMethod());
        $this->assertSame('https', $request->getUri()->getScheme());
        $this->assertSame('api.weixin.qq.com', $request->getUri()->getHost());
        $this->assertSame($path, $request->getUri()->getPath());
        parse_str($request->getUri()->getQuery(), $query);
        $this->assertSame(['access_token' => self::ACCESS_TOKEN], $query);
        $this->assertSame('', (string) $request->getBody());
    }

    /** @dataProvider ipEndpoints */
    public function testRequestsCorrectEndpointUsingCachedPlatformToken($method, $path)
    {
        $ipList = ['203.0.113.7', '198.51.100.0/24', '2001:db8::/32'];
        $payload = ['ip_list' => $ipList, 'errcode' => 0, 'errmsg' => 'ok'];
        $app = $this->createApp([new Response(200, [], json_encode($payload))]);

        $this->assertInstanceOf(Basic::class, $app->basic);
        $this->assertSame($app->basic, $app['basic']);
        $result = $app->basic->$method();

        $this->assertInstanceOf(Collection::class, $result);
        $this->assertSame($payload, $result->getAll());
        $this->assertSame($ipList, $result['ip_list']);
        $this->assertCount(1, $this->history);
        $this->assertIpRequest(0, $path);
    }

    /** @dataProvider ipEndpoints */
    public function testFetchesAndCachesPlatformTokenWhenMissing($method, $path)
    {
        $ipList = ['203.0.113.7'];
        $app = $this->createApp([
            new Response(200, [], json_encode([
                'component_access_token' => self::ACCESS_TOKEN,
                'expires_in' => 7200,
            ])),
            new Response(200, [], json_encode(['ip_list' => $ipList])),
            new Response(200, [], json_encode(['ip_list' => $ipList])),
        ], false);

        $this->assertSame($ipList, $app->basic->$method()['ip_list']);
        $this->assertSame($ipList, $app->basic->$method()['ip_list']);
        $this->assertCount(3, $this->history);
        $tokenRequest = $this->history[0]['request'];
        $this->assertSame('POST', $tokenRequest->getMethod());
        $this->assertSame('https://api.weixin.qq.com/cgi-bin/component/api_component_token',
            (string) $tokenRequest->getUri());
        $this->assertSame([
            'component_appid' => self::APP_ID,
            'component_appsecret' => self::APP_SECRET,
            'component_verify_ticket' => self::VERIFY_TICKET,
        ], json_decode((string) $tokenRequest->getBody(), true));
        $this->assertSame(self::ACCESS_TOKEN, $app->cache->fetch(self::TOKEN_CACHE_KEY));
        $this->assertIpRequest(1, $path);
        $this->assertIpRequest(2, $path);
    }

    /** @dataProvider ipEndpoints */
    public function testPropagatesWechatError($method, $path)
    {
        $app = $this->createApp([
            new Response(200, [], '{"errcode":40013,"errmsg":"invalid appid"}'),
        ]);

        try {
            $app->basic->$method();
            $this->fail('微信接口错误必须抛出异常，不能作为空名单返回。');
        } catch (HttpException $exception) {
            $this->assertSame(40013, $exception->getCode());
            $this->assertSame('invalid appid', $exception->getMessage());
        }
        $this->assertCount(1, $this->history);
        $this->assertIpRequest(0, $path);
    }

    /** @dataProvider ipEndpoints */
    public function testCredentialFailureStopsBeforeIpQuery($method, $path)
    {
        $app = $this->createApp([
            new Response(200, [], '{"errcode":40013,"errmsg":"invalid component appid"}'),
        ], false);

        try {
            $app->basic->$method();
            $this->fail('凭据获取失败后不能继续查询 IP。');
        } catch (HttpException $exception) {
            $this->assertSame(40013, $exception->getCode());
            $this->assertSame('invalid component appid', $exception->getMessage());
        }
        $this->assertCount(1, $this->history);
        $this->assertSame('/cgi-bin/component/api_component_token',
            $this->history[0]['request']->getUri()->getPath());
        $this->assertFalse($app->cache->fetch(self::TOKEN_CACHE_KEY));
    }

    /** @dataProvider ipEndpoints */
    public function testRejectsMalformedJson($method, $path)
    {
        $app = $this->createApp([new Response(200, [], '{invalid-json}')]);

        try {
            $app->basic->$method();
            $this->fail('无效响应不能作为可用名单返回。');
        } catch (HttpException $exception) {
            $this->assertStringStartsWith('Failed to parse JSON:', $exception->getMessage());
        }
        $this->assertCount(1, $this->history);
        $this->assertIpRequest(0, $path);
    }

    /** @dataProvider ipEndpoints */
    public function testPreservesEmptyIpList($method, $path)
    {
        $app = $this->createApp([new Response(200, [], '{"ip_list":[]}')]);

        $this->assertSame([], $app->basic->$method()['ip_list']);
        $this->assertCount(1, $this->history);
        $this->assertIpRequest(0, $path);
    }

    /** @dataProvider ipEndpoints */
    public function testPropagatesNetworkFailure($method, $path)
    {
        $failure = new ConnectException('Connection failed',
            new Request('GET', 'https://api.weixin.qq.com' . $path));
        $app = $this->createApp([$failure]);

        try {
            $app->basic->$method();
            $this->fail('网络失败不能作为空名单返回。');
        } catch (ConnectException $exception) {
            $this->assertSame($failure, $exception);
        }
        $this->assertCount(1, $this->history);
        $this->assertIpRequest(0, $path);
    }

    /** @dataProvider ipEndpoints */
    public function testRejectsHttpFailure($method, $path)
    {
        $app = $this->createApp([new Response(503, [], '{"ip_list":["203.0.113.7"]}')]);

        try {
            $app->basic->$method();
            $this->fail('HTTP 错误响应不能作为可用名单返回。');
        } catch (ServerException $exception) {
            $this->assertSame(503, $exception->getResponse()->getStatusCode());
        }
        $this->assertCount(1, $this->history);
        $this->assertIpRequest(0, $path);
    }
}
