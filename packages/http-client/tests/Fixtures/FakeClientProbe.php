<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use PsrComponents\Http\Client\Testing\FakeClient;
use PsrComponents\Http\Message\Request;
use PsrComponents\Http\Message\Response;

final class FakeClientProbe extends TestCase
{
    public function testPassingAssertion(): void
    {
        $client = new FakeClient();
        $client->respond('*', new Response(200));
        $client->sendRequest(new Request('GET', 'https://api.example.com/users'));
        $client->assertSent('GET https://api.example.com/users');
    }

    public function testFailingAssertion(): void
    {
        new FakeClient()->assertSent('GET https://api.example.com/users');
    }
}
