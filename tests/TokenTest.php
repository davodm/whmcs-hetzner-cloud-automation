<?php

final class TokenTest extends TestCase
{
    public function testParamsTokenIsUsedAsStored(): void
    {
        $plain = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789ab';
        $this->assertSame($plain, hetznercloud_Token(['serveraccesshash' => $plain]));
    }

    public function testEncryptedLegacyValueIsStillUnlocked(): void
    {
        $plain = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789ab';
        $this->assertSame($plain, hetznercloud_Token(['serveraccesshash' => encrypt($plain)]));
    }
}
