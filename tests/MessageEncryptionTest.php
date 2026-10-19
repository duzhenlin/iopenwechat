<?php

use Doctrine\Common\Cache\ArrayCache;
use IopenWechat\Core\App;
use IopenWechat\Core\Exceptions\FaultException;
use IopenWechat\Core\Helper\XmlHelper;
use IopenWechat\Message\Message;
use IopenWechat\Server\Wxcrypt;
use Symfony\Component\HttpFoundation\Request;

class MessageEncryptionTest extends PHPUnit_Framework_TestCase
{
    const APP_ID = 'wx-test-component';
    const TOKEN = 'test-only-callback-token';
    const TIMESTAMP = '1792370000';
    const NONCE = 'test-only-nonce';

    private function createCrypt($appId = self::APP_ID)
    {
        return new Wxcrypt(self::TOKEN, rtrim(base64_encode(str_repeat('k', 32)), '='), $appId);
    }

    private function createApp($forceEncrypt = true)
    {
        return new App([
            'appid' => self::APP_ID,
            'token' => self::TOKEN,
            'encodingAesKey' => rtrim(base64_encode(str_repeat('k', 32)), '='),
            'force_encrypt' => $forceEncrypt,
            'cache' => new ArrayCache(),
        ]);
    }

    private function plaintext()
    {
        // 还原事件中的图片消息形态；测试处理函数不会访问 PicUrl。
        return XmlHelper::build([
            'ToUserName' => 'gh_test',
            'FromUserName' => 'test_sender',
            'MsgType' => 'image',
            'PicUrl' => 'http://10.0.117.40:80/',
            'MediaId' => 'test_media',
            'MsgId' => '1234567890123456',
        ]);
    }

    private function encrypted($plaintext, $appId = self::APP_ID)
    {
        $body = '';
        $this->assertSame(0, $this->createCrypt($appId)->encryptMsg(
            $plaintext, self::TIMESTAMP, self::NONCE, $body
        ));
        $xml = new DOMDocument();
        $this->assertTrue($xml->loadXML($body));
        return [$body, [
            'msg_signature' => $xml->getElementsByTagName('MsgSignature')->item(0)->nodeValue,
            'timestamp' => self::TIMESTAMP,
            'nonce' => self::NONCE,
        ]];
    }

    private function request($body, array $query = [])
    {
        return Request::create('/callback?' . http_build_query($query), 'POST', [], [], [], [
            'CONTENT_TYPE' => 'application/xml',
        ], $body);
    }

    private function assertRejectedBeforeHandler(App $app, Request $request)
    {
        $app['request'] = $request;
        $handled = false;
        $app->message->setMessageHandler(function () use (&$handled) {
            $handled = true;
            return '';
        });
        try {
            $app->message->reply();
            $this->fail('An invalid callback was accepted.');
        } catch (FaultException $exception) {
            $this->assertSame('decrypt error!', $exception->getMessage());
        }
        $this->assertFalse($handled, 'Invalid callbacks must never reach business code.');
    }

    public function plaintextModes()
    {
        return [
            'missing mode' => [[]],
            'plaintext mode' => [['encrypt_type' => 'raw']],
            'empty mode' => [['encrypt_type' => '']],
            'claimed AES mode' => [['encrypt_type' => 'aes']],
            'forged signature' => [['signature' => 'abc', 'timestamp' => '1', 'nonce' => '1']],
            'request cannot override config' => [['force_encrypt' => '0']],
        ];
    }

    /** @dataProvider plaintextModes */
    public function testForcedEncryptionRejectsPlaintextBeforeBusinessHandling(array $query)
    {
        $this->assertRejectedBeforeHandler($this->createApp(), $this->request($this->plaintext(), $query));
    }

    public function encryptedModes()
    {
        return [
            'missing mode' => [[]],
            'AES mode' => [['encrypt_type' => 'aes']],
            'attempted downgrade' => [['encrypt_type' => 'raw']],
        ];
    }

    /** @dataProvider encryptedModes */
    public function testValidCiphertextUsesServerPolicyAndEncryptsBusinessReply(array $query)
    {
        list($body, $signedQuery) = $this->encrypted($this->plaintext());
        $app = $this->createApp();
        $app['request'] = $this->request($body, array_merge($signedQuery, $query));
        $handled = 0;
        $app->message->setMessageHandler(function ($message) use (&$handled) {
            ++$handled;
            $this->assertSame('image', $message->MsgType);
            return 'test reply';
        });
        $response = $app->message->reply();
        $this->assertSame(1, $handled);
        $this->assertNotContains('test reply', $response);
        $xml = new DOMDocument();
        $this->assertTrue($xml->loadXML($response));
        $decrypted = '';
        $this->assertSame(0, $this->createCrypt()->decryptMsg(
            $xml->getElementsByTagName('MsgSignature')->item(0)->nodeValue,
            self::TIMESTAMP, self::NONCE, $response, $decrypted
        ));
        $this->assertContains('test reply', $decrypted);
    }

    public function testForgedEncryptedSignatureIsRejected()
    {
        list($body, $query) = $this->encrypted($this->plaintext());
        $query['msg_signature'] = 'abc';
        $this->assertRejectedBeforeHandler($this->createApp(), $this->request($body, $query));
    }

    public function testMissingEncryptedSignatureIsRejected()
    {
        list($body, $query) = $this->encrypted($this->plaintext());
        unset($query['msg_signature']);
        $this->assertRejectedBeforeHandler($this->createApp(), $this->request($body, $query));
    }

    public function testCiphertextForAnotherAppIsRejected()
    {
        list($body, $query) = $this->encrypted($this->plaintext(), 'wx-other-component');
        $this->assertRejectedBeforeHandler($this->createApp(), $this->request($body, $query));
    }

    public function testSuccessAcknowledgementRemainsSupported()
    {
        list($body, $query) = $this->encrypted($this->plaintext());
        $app = $this->createApp();
        $app['request'] = $this->request($body, $query);
        $app->message->setMessageHandler(function () { return ''; });
        $this->assertSame('success', $app->message->reply());
    }

    public function testLegacyConstructorKeepsItsOptionalModeBehavior()
    {
        $message = new Message($this->createCrypt(), $this->request($this->plaintext()), new XmlHelper());
        $this->assertSame('image', $message->getMessage()['MsgType']);
    }

    public function testExplicitFalseKeepsLegacyModeSelection()
    {
        $app = $this->createApp(false);
        $app['request'] = $this->request($this->plaintext());
        $this->assertSame('image', $app->message->getMessage()['MsgType']);
    }

    public function testReplyEncryptionFailureDoesNotReturnPlaintext()
    {
        list($body, $query) = $this->encrypted($this->plaintext());
        $app = $this->createApp();
        $app['request'] = $this->request($body, $query);
        $app['wxcrypt'] = new FailingReplyEncryptionCrypt(
            self::TOKEN, rtrim(base64_encode(str_repeat('k', 32)), '='), self::APP_ID
        );
        $app->message->setMessageHandler(function () { return 'private reply'; });
        try {
            $app->message->reply();
            $this->fail('Encryption failure returned a response.');
        } catch (FaultException $exception) {
            $this->assertSame('encrypt error!', $exception->getMessage());
        }
    }

    public function testEncryptedUrlVerificationUsesConfiguredAppId()
    {
        list($body, $query) = $this->encrypted('test-challenge');
        $xml = new DOMDocument();
        $xml->loadXML($body);
        $query['echostr'] = $xml->getElementsByTagName('Encrypt')->item(0)->nodeValue;
        $app = $this->createApp();
        $app['request'] = Request::create('/callback?' . http_build_query($query), 'GET');
        $this->assertSame('test-challenge', $app->message->reply());
    }
}

class FailingReplyEncryptionCrypt extends Wxcrypt
{
    public function encryptMsg($replyMsg, $timeStamp, $nonce, &$encryptMsg)
    {
        return -1;
    }
}
