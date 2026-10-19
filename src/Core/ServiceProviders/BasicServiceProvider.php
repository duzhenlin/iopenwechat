<?php

namespace IopenWechat\Core\ServiceProviders;

use IopenWechat\Basic\Basic;
use Pimple\Container;
use Pimple\ServiceProviderInterface;

class BasicServiceProvider implements ServiceProviderInterface
{
    public function register(Container $pimple)
    {
        $pimple['basic'] = function () use ($pimple) {
            return new Basic($pimple['access_token']);
        };
    }
}
