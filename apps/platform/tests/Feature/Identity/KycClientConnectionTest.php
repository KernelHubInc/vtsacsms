<?php

declare(strict_types=1);

namespace Tests\Feature\Identity;

use App\Modules\Identity\Application\Kyc\KycException;
use App\Modules\Identity\Infrastructure\Kyc\KycClient;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class KycClientConnectionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config()->set([
            'kyc.url' => 'https://kyc.example.test:8443',
            'kyc.request_secret' => str_repeat('a', 32),
            'kyc.private_address' => '',
        ]);
    }

    public function test_private_resolution_is_scoped_to_kyc_and_preserves_tls_hostname(): void
    {
        config()->set('kyc.private_address', '10.77.0.2');
        $options = [];
        Http::fake(function (Request $request, array $requestOptions) use (&$options) {
            $options[$request->url()] = $requestOptions;

            return Http::response(['ok' => true]);
        });

        $result = app(KycClient::class)->request('POST', '/private/v2/live', []);
        Http::get('https://kyc.example.test:8443/unrelated');

        $this->assertSame(['ok' => true], $result);
        $kyc = $options['https://kyc.example.test:8443/private/v2/live'];
        $this->assertSame(['kyc.example.test:8443:10.77.0.2'], $kyc['curl'][CURLOPT_RESOLVE] ?? null);
        $this->assertNotSame(false, $kyc['verify'] ?? true);
        $this->assertArrayNotHasKey(CURLOPT_RESOLVE, $options['https://kyc.example.test:8443/unrelated']['curl'] ?? []);
    }

    public function test_default_resolution_is_unchanged_when_no_private_address_is_configured(): void
    {
        Http::fake(function (Request $request, array $options) {
            $this->assertArrayNotHasKey(CURLOPT_RESOLVE, $options['curl'] ?? []);

            return Http::response(['ok' => true]);
        });

        $this->assertSame(['ok' => true], app(KycClient::class)->request('POST', '/private/v2/live', []));
        Http::assertSentCount(1);
    }

    #[DataProvider('invalidAddresses')]
    public function test_invalid_private_address_fails_without_public_fallback(string $address): void
    {
        config()->set('kyc.private_address', $address);
        Http::fake();

        try {
            app(KycClient::class)->request('POST', '/private/v2/live', []);
            $this->fail('Invalid private destination was accepted.');
        } catch (KycException $exception) {
            $this->assertSame('KYC_NOT_CONFIGURED', $exception->errorCode);
        }

        Http::assertNothingSent();
    }

    /** @return array<int, array{string}> */
    public static function invalidAddresses(): array
    {
        return array_map(static fn (string $address): array => [$address], [
            '8.8.8.8', '127.0.0.1', '0.0.0.0', '::1', 'localhost', '10.77.0.2:8443',
        ]);
    }
}
