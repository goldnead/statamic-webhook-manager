<?php

namespace Goldnead\WebhookManager\Tests\Feature;

use Goldnead\WebhookManager\Actions\SendSlackWebhookAction;
use Goldnead\WebhookManager\Exceptions\InternalTargetBlocked;
use Goldnead\WebhookManager\Services\FailureClassifier;
use Goldnead\WebhookManager\Services\Http\HttpClient;
use Goldnead\WebhookManager\Services\Http\InternalTargetGuard;
use Goldnead\WebhookManager\Tests\TestCase;
use Goldnead\WebhookManager\ValueObjects\ExecutionContext;
use Goldnead\WebhookManager\ValueObjects\TriggerEvent;
use Goldnead\WebhookManager\WebhookManagerServiceProvider;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Uri;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\UriInterface;

/**
 * SSRF: a webhook URL is typed in the CP, but the request leaves from the
 * server, which reaches loopback services, the private network and the cloud
 * metadata endpoint. DNS and the wire are stubbed; everything in between is real.
 */
class OutboundRefusesInternalTargetsTest extends TestCase
{
    /** @var list<RequestInterface> */
    protected array $sent = [];

    /** @var list<array<string, mixed>> */
    protected array $options = [];

    /**
     * @param  array<string, list<string>>  $dns
     * @param  list<Response>  $responses
     */
    protected function wire(array $dns = [], array $responses = []): void
    {
        $mock = new MockHandler($responses ?: [new Response(200, [], 'ok')]);

        $this->app->instance(InternalTargetGuard::class, new InternalTargetGuard(
            function (RequestInterface $request, array $options) use ($mock) {
                $this->sent[] = $request;
                $this->options[] = $options;

                return $mock($request, $options);
            },
            fn (string $host): array => $dns[$host] ?? [],
        ));
    }

    protected function deliver(string $url, bool $followRedirects = true): array
    {
        return $this->app->make(HttpClient::class)->send(
            ['method' => 'POST', 'url' => $url, 'headers' => [], 'body' => '{}'],
            5,
            $followRedirects,
        );
    }

    /** @return array<string, array{string}> */
    public static function internalAddresses(): array
    {
        return array_map(fn (string $url) => [$url], [
            'loopback' => 'http://127.0.0.1/hook',
            'loopback, other octet' => 'http://127.8.9.1:8080/hook',
            'unspecified' => 'http://0.0.0.0/hook',
            'private 10/8' => 'https://10.1.2.3/hook',
            'private 172.16/12' => 'https://172.20.0.5/hook',
            'private 192.168/16' => 'https://192.168.178.1/hook',
            'link-local' => 'http://169.254.10.10/hook',
            'cloud metadata' => 'http://169.254.169.254/latest/meta-data/',
            'alibaba metadata, carrier-grade NAT' => 'http://100.100.100.200/latest/meta-data/',
            'multicast' => 'http://224.0.0.1/hook',
            'broadcast' => 'http://255.255.255.255/hook',
            'ipv6 loopback' => 'http://[::1]/hook',
            'ipv6 unspecified' => 'http://[::]/hook',
            'ipv6 unique local (aws metadata)' => 'http://[fd00:ec2::254]/latest/',
            'ipv6 link-local' => 'http://[fe80::1]/hook',
            'ipv6 multicast' => 'http://[ff02::1]/hook',
            'ipv4-mapped' => 'http://[::ffff:127.0.0.1]/hook',
            'ipv4-mapped, hex' => 'http://[::ffff:a9fe:a9fe]/hook',
            'ipv4-compatible' => 'http://[::127.0.0.1]/hook',
            'nat64' => 'http://[64:ff9b::a9fe:a9fe]/hook',
            '6to4' => 'http://[2002:7f00:1::]/hook',
            'teredo' => 'http://[2001:0:7f00:1::1]/hook',
            'ipv4-translated' => 'http://[::ffff:0:a9fe:a9fe]/hook',
            'ipv6 site-local' => 'http://[fec0::1]/hook',
            'azure wire server' => 'http://168.63.129.16/metadata/',
        ]);
    }

    #[Test]
    #[DataProvider('internalAddresses')]
    public function an_internal_address_is_never_called(string $url): void
    {
        $this->wire();

        $result = $this->deliver($url);

        $this->assertSame([], $this->sent);
        $this->assertFalse($result['ok']);
        $this->assertSame('blocked', $result['error_kind']);
    }

    /** @return array<string, array{string}> */
    public static function numericLoopbacks(): array
    {
        return [
            'decimal' => ['http://2130706433/hook'],
            'hex' => ['http://0x7f000001/hook'],
            'octal' => ['http://0177.0.0.1/hook'],
            'short' => ['http://127.1/hook'],
            'localhost' => ['http://localhost/hook'],
            'localhost with trailing dot' => ['http://localhost./hook'],
        ];
    }

    /** Uses the real resolver: these spellings are resolved without a DNS server. */
    #[Test]
    #[DataProvider('numericLoopbacks')]
    public function other_spellings_of_loopback_are_never_called(string $url): void
    {
        $this->app->instance(InternalTargetGuard::class, new InternalTargetGuard(
            function (RequestInterface $request) {
                $this->sent[] = $request;

                return new Response(200);
            },
        ));

        $this->assertFalse($this->deliver($url)['ok']);
        $this->assertSame([], $this->sent);
    }

    #[Test]
    public function a_hostname_pointing_inside_is_never_called_even_with_a_public_address_next_to_it(): void
    {
        $this->wire(['mixed.example.com' => ['93.184.215.14', '10.0.0.5']]);

        $result = $this->deliver('https://mixed.example.com/hook');

        $this->assertSame([], $this->sent);
        $this->assertSame('blocked', $result['error_kind']);
    }

    #[Test]
    public function a_redirect_to_an_internal_target_is_not_followed(): void
    {
        foreach (['http://169.254.169.254/latest/', 'http://inside.example.com/'] as $location) {
            $this->sent = [];
            $this->wire(
                ['hooks.example.com' => ['93.184.215.14'], 'inside.example.com' => ['127.0.0.1']],
                [new Response(307, ['Location' => $location]), new Response(200, [], 'secret')],
            );

            $result = $this->deliver('https://hooks.example.com/hook');

            $this->assertCount(1, $this->sent, $location);
            $this->assertSame('blocked', $result['error_kind']);
            $this->assertNull($result['body']);
        }
    }

    #[Test]
    public function a_public_target_is_called_on_exactly_the_checked_addresses(): void
    {
        $this->wire(
            ['hooks.example.com' => ['93.184.215.14', '2606:4700::1111'], 'next.example.com' => ['93.184.215.15']],
            [new Response(307, ['Location' => 'http://next.example.com:8080/b']), new Response(200, [], 'ok')],
        );

        $result = $this->deliver('https://hooks.example.com/a');

        $this->assertTrue($result['ok']);
        $this->assertSame(200, $result['status']);
        // Pinned per hop, so a second DNS answer cannot swap the target.
        $this->assertSame(['hooks.example.com:443:93.184.215.14,[2606:4700::1111]'], $this->options[0]['curl'][CURLOPT_RESOLVE]);
        $this->assertSame(['next.example.com:8080:93.184.215.15'], $this->options[1]['curl'][CURLOPT_RESOLVE]);
    }

    #[Test]
    public function an_unresolvable_host_stays_a_retryable_network_error(): void
    {
        $this->wire();

        $result = $this->deliver('https://gone.example.com/hook');

        $this->assertSame([], $this->sent);
        $this->assertSame('network', $result['error_kind']);
    }

    #[Test]
    public function an_international_hostname_is_checked_in_the_form_that_goes_on_the_wire(): void
    {
        $this->wire(['xn--mller-kva.example' => ['93.184.215.14']]);

        $this->assertTrue($this->deliver('https://müller.example/hook')['ok']);
        $this->assertSame('xn--mller-kva.example', $this->sent[0]->getUri()->getHost());
        $this->assertSame('xn--mller-kva.example', $this->sent[0]->getHeaderLine('Host'));
    }

    /**
     * curl decodes `%68` before it resolves. Guzzle refuses such hosts since
     * 7.15.2, Laravel allows older releases, so the guard is called directly.
     */
    #[Test]
    public function a_percent_encoded_hostname_is_checked_in_the_form_curl_resolves(): void
    {
        $guard = fn (array $dns) => new InternalTargetGuard(
            function (RequestInterface $request, array $options) {
                $this->sent[] = $request;
                $this->options[] = $options;
            },
            fn (string $host): array => $dns[$host] ?? [],
        );
        $request = $this->createStub(RequestInterface::class);
        $uri = $this->createStub(UriInterface::class);
        $uri->method('getHost')->willReturn('local%68ost');
        $uri->method('getScheme')->willReturn('http');
        $uri->method('withHost')->willReturnCallback(fn (string $host) => new Uri("http://{$host}/"));
        $request->method('getUri')->willReturn($uri);
        $request->method('withUri')->willReturnCallback(fn (UriInterface $uri) => new Request('POST', $uri));

        try {
            $guard(['local%68ost' => ['93.184.215.14'], 'localhost' => ['127.0.0.1']])($request, []);
            $this->fail('not blocked');
        } catch (InternalTargetBlocked) {
            $this->assertSame([], $this->sent);
        }

        $guard(['localhost' => ['93.184.215.14']])($request, []);
        $this->assertSame('localhost', $this->sent[0]->getUri()->getHost());
        $this->assertSame(['localhost:80:93.184.215.14'], $this->options[0]['curl'][CURLOPT_RESOLVE]);
    }

    #[Test]
    public function a_public_ipv4_receiver_behind_nat64_stays_reachable(): void
    {
        // 64:ff9b::5db8:d70e = 93.184.215.14, what DNS64 answers on an IPv6-only host.
        $this->wire(['hooks.example.com' => ['64:ff9b::5db8:d70e']]);

        $this->assertTrue($this->deliver('https://hooks.example.com/hook')['ok']);
    }

    #[Test]
    public function the_opt_out_works_with_a_config_file_published_before_it_existed(): void
    {
        $http = config('webhook-manager.http');
        unset($http['allow_internal_targets']);
        config()->set('webhook-manager.http', $http);

        $_ENV['WEBHOOK_MANAGER_ALLOW_INTERNAL_TARGETS'] = 'true';
        try {
            (new \ReflectionMethod(WebhookManagerServiceProvider::class, 'bootWebhookConfig'))
                ->invoke($this->app->getProvider(WebhookManagerServiceProvider::class));
        } finally {
            unset($_ENV['WEBHOOK_MANAGER_ALLOW_INTERNAL_TARGETS']);
        }

        $this->assertTrue(config('webhook-manager.http.allow_internal_targets'));
    }

    #[Test]
    public function a_blocked_target_is_a_configuration_error_and_not_retried(): void
    {
        $this->assertSame(
            FailureClassifier::CONFIGURATION,
            (new FailureClassifier)->classify(['ok' => false, 'error_kind' => 'blocked', 'error_message' => 'x']),
        );
    }

    #[Test]
    public function the_slack_rule_action_refuses_internal_targets_too(): void
    {
        $this->wire();

        $result = (new SendSlackWebhookAction)->execute(
            ['url' => 'http://169.254.169.254/', 'text' => 'x'],
            new ExecutionContext(new TriggerEvent('test', 'event', null, [])),
        );

        $this->assertSame([], $this->sent);
        $this->assertFalse($result->ok);
        $this->assertStringContainsString('internal address', $result->message);
    }

    #[Test]
    public function an_install_can_opt_out(): void
    {
        config()->set('webhook-manager.http.allow_internal_targets', true);
        $this->wire();

        $this->assertTrue($this->deliver('http://127.0.0.1:5678/hook')['ok']);
        $this->assertCount(1, $this->sent);
    }
}
