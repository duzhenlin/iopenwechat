<?php

namespace IopenWechat\Basic;

use IopenWechat\Core\AbstractAPI;
use IopenWechat\Core\Collection;
use IopenWechat\Core\Exceptions\HttpException;
use IopenWechat\Server\AccessToken;

class Basic extends AbstractAPI
{
    const GET_CALLBACK_IP_URL = 'https://api.weixin.qq.com/cgi-bin/getcallbackip';
    const GET_API_DOMAIN_IP_URL = 'https://api.weixin.qq.com/cgi-bin/get_api_domain_ip';

    /** @var AccessToken */
    protected $accessToken;

    public function __construct(AccessToken $accessToken)
    {
        $this->accessToken = $accessToken;
    }

    /**
     * 获取微信回调推送的来源 IP 或网段，用于回调来源白名单。
     *
     * @return Collection
     * @throws HttpException
     */
    public function getCallbackIp()
    {
        // 接口支持平台凭据，但查询参数名仍须使用 access_token。
        return $this->parseJSON('get', [self::GET_CALLBACK_IP_URL, [
            'access_token' => $this->accessToken->getCacheToken(),
        ]]);
    }

    /**
     * 获取 api.weixin.qq.com 的服务 IP 或网段，用于主动调用的出站限制。
     *
     * @return Collection
     * @throws HttpException
     */
    public function getApiDomainIp()
    {
        return $this->parseJSON('get', [self::GET_API_DOMAIN_IP_URL, [
            'access_token' => $this->accessToken->getCacheToken(),
        ]]);
    }
}
