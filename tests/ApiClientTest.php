<?php

final class ApiClientTest extends TestCase
{
    public function testSuccessfulGetReturnsData(): void
    {
        $this->api->on('GET locations', [200, ['locations' => [['name' => 'fsn1']]]]);

        $result = hetznercloud_Request($this->params, 'GET', 'locations');

        $this->assertTrue($result['success']);
        $this->assertSame('fsn1', $result['data']['locations'][0]['name']);
    }

    public function testApiErrorMessageIsSurfaced(): void
    {
        $this->api->on('POST servers', [422, ['error' => ['code' => 'uniqueness_error', 'message' => 'name is already used']]]);

        $result = hetznercloud_Request($this->params, 'POST', 'servers', ['name' => 'x']);

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('name is already used', $result['message']);
    }

    public function testRateLimitedRequestIsRetriedAfterRetryAfterHeader(): void
    {
        $this->api->on('POST servers/1/actions/poweron', [
            [429, ['error' => ['code' => 'rate_limit_exceeded', 'message' => 'slow down']], ['retry-after' => '4']],
            [201, ['action' => ['id' => 1, 'status' => 'running']]],
        ]);

        $result = hetznercloud_Request($this->params, 'POST', 'servers/1/actions/poweron');

        $this->assertTrue($result['success']);
        $this->assertSame([4], $this->api->sleeps);
        $this->assertCount(2, $this->api->calls);
    }

    public function testRetryDelayIsBoundedAndFallsBackToBackoff(): void
    {
        $this->assertSame(10, hetznercloud_RetryDelay(0, ['retry-after' => '3600']));
        $this->assertSame(4, hetznercloud_RetryDelay(2, []));
        $this->assertSame(1, hetznercloud_RetryDelay(0, ['retry-after' => '0']));
        $this->assertSame(2, hetznercloud_RetryDelay(1, ['retry-after' => 'Wed, 21 Oct 2026 07:28:00 GMT']));
    }

    public function testRateLimitGivesUpAfterBoundedRetries(): void
    {
        $this->api->on('GET servers', [429, ['error' => ['code' => 'rate_limit_exceeded', 'message' => 'slow down']]]);

        $result = hetznercloud_Request($this->params, 'GET', 'servers');

        $this->assertFalse($result['success']);
        $this->assertSame('rate_limit_exceeded', $result['error_code']);
        $this->assertCount(HETZNERCLOUD_MAX_RETRIES + 1, $this->api->calls);
    }

    public function testGetIsRetriedOn5xxButPostIsNot(): void
    {
        $this->api
            ->on('GET servers', [[502, []], [200, ['servers' => []]]])
            ->on('POST servers', [502, []]);

        $this->assertTrue(hetznercloud_Request($this->params, 'GET', 'servers')['success']);

        $before = count($this->api->calls);
        $this->assertFalse(hetznercloud_Request($this->params, 'POST', 'servers', ['name' => 'x'])['success']);
        $this->assertSame($before + 1, count($this->api->calls), 'POST sent exactly once');
    }
}
