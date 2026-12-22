<?php

declare(strict_types=1);

namespace Tests\Unit\Logging;

use App\Logging\SensitiveDataRedactor;
use Illuminate\Log\Logger as IlluminateLogger;
use Monolog\DateTimeImmutable;
use Monolog\Handler\StreamHandler;
use Monolog\Level;
use Monolog\Logger;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Attributes\TestCategory;

/**
 * Sentinel test: verifies that the SensitiveDataRedactor processor
 * strips credentials, tokens, and other secrets from every part of
 * a Monolog log record before it reaches the handler.
 *
 * Uses unique sentinel values for each sensitive field and asserts
 * that none of them survive redaction in the message, context, or
 * extra sections of the record.
 */
#[TestCategory(TestCategory::PURE_UNIT)]
final class SensitiveDataRedactorTest extends TestCase
{
    private SensitiveDataRedactor $redactor;

    protected function setUp(): void
    {
        $this->redactor = SensitiveDataRedactor::instance();
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function sensitiveKeysProvider(): array
    {
        return [
            'password' => ['password', 'fake-password-value-1'],
            'password_confirmation' => ['password_confirmation', 'fake-pass-confirm-2'],
            'current_password' => ['current_password', 'fake-current-pw-3'],
            'passhash' => ['passhash', 'fake-passhash-value-4'],
            'passkey' => ['passkey', 'fake-passkey-value-5'],
            'auth_key' => ['auth_key', 'fake-auth-key-value-6'],
            'secret' => ['secret', 'fake-secret-value-7'],
            'editsecret' => ['editsecret', 'fake-edit-secret-8'],
            'token' => ['token', 'fake-token-value-9'],
            'signature' => ['signature', 'fake-sig-value-10'],
            'verity' => ['verity', 'fake-verity-value-11'],
            'authorization' => ['authorization', 'fake-bearer-value-12'],
            'cookie' => ['cookie', 'fake-cookie-value-13'],
            'csrf_token' => ['csrf_token', 'fake-csrf-value-14'],
            '_token' => ['_token', 'fake-form-token-15'],
            'hash' => ['hash', 'fake-hash-value-16'],
            'nonce' => ['nonce', 'fake-nonce-value-17'],
            'api_key' => ['api_key', 'fake-api-key-value-18'],
            'access_token' => ['access_token', 'fake-access-value-19'],
            'refresh_token' => ['refresh_token', 'fake-refresh-value-20'],
            'two_step_secret' => ['two_step_secret', 'fake-two-step-value-21'],
            'client_secret' => ['client_secret', 'fake-client-secret-22'],
        ];
    }

    /**
     * @param  string  $key  Sensitive key name.
     * @param  string  $value  Unique sentinel value.
     */
    #[DataProvider('sensitiveKeysProvider')]
    public function test_context_array_redacts_sensitive_key(string $key, string $value): void
    {
        $record = $this->makeRecord('test', [$key => $value, 'safe' => 'keep_me']);
        $redacted = $this->redactRecord($record);

        $this->assertSame('[REDACTED]', $redacted->context[$key]);
        $this->assertStringNotContainsString($value, (string) json_encode($redacted->context));
        $this->assertSame('keep_me', $redacted->context['safe']);
    }

    /**
     * @param  string  $key  Sensitive key name.
     * @param  string  $value  Unique sentinel value.
     */
    #[DataProvider('sensitiveKeysProvider')]
    public function test_message_string_redacts_json_pattern(string $key, string $value): void
    {
        $message = sprintf('fail: params: {"%s":"%s","username":"bob"}', $key, $value);
        $record = $this->makeRecord($message, []);
        $redacted = $this->redactRecord($record);

        $this->assertStringNotContainsString($value, $redacted->message);
        $this->assertStringContainsString('[REDACTED]', $redacted->message);
        $this->assertStringContainsString('"username":"bob"', $redacted->message);
    }

    /**
     * @param  string  $key  Sensitive key name.
     * @param  string  $value  Unique sentinel value.
     */
    #[DataProvider('sensitiveKeysProvider')]
    public function test_message_string_redacts_query_string_pattern(string $key, string $value): void
    {
        $message = sprintf('request: %s=%s&username=bob', $key, $value);
        $record = $this->makeRecord($message, []);
        $redacted = $this->redactRecord($record);

        $this->assertStringNotContainsString($value, $redacted->message);
        $this->assertStringContainsString('[REDACTED]', $redacted->message);
        $this->assertStringContainsString('username=bob', $redacted->message);
    }

    /**
     * @param  string  $key  Sensitive key name.
     * @param  string  $value  Unique sentinel value.
     */
    #[DataProvider('sensitiveKeysProvider')]
    public function test_nested_context_redacts_sensitive_key(string $key, string $value): void
    {
        $record = $this->makeRecord('test', [
            'user' => [
                'username' => 'bob',
                $key => $value,
            ],
        ]);
        $redacted = $this->redactRecord($record);

        $this->assertSame('[REDACTED]', $redacted->context['user'][$key]);
        $this->assertSame('bob', $redacted->context['user']['username']);
        $this->assertStringNotContainsString($value, (string) json_encode($redacted->context));
    }

    /**
     * @param  string  $key  Sensitive key name.
     * @param  string  $value  Unique sentinel value.
     */
    #[DataProvider('sensitiveKeysProvider')]
    public function test_extra_section_redacts_sensitive_key(string $key, string $value): void
    {
        $record = $this->makeRecord('test', []);
        $record->extra = [$key => $value, 'request_id' => 'abc-123'];
        $redacted = $this->redactRecord($record);

        $this->assertSame('[REDACTED]', $redacted->extra[$key]);
        $this->assertSame('abc-123', $redacted->extra['request_id']);
        $this->assertStringNotContainsString($value, (string) json_encode($redacted->extra));
    }

    public function test_compound_key_substring_match_redacts(): void
    {
        $record = $this->makeRecord('test', [
            'old_passkey' => 'SENTINEL_OLD_PASSKEY',
            'passhash_algo' => 'SENTINEL_ALGO',
            'user_secret' => 'SENTINEL_USER_SECRET',
        ]);
        $redacted = $this->redactRecord($record);

        $this->assertSame('[REDACTED]', $redacted->context['old_passkey']);
        $this->assertSame('[REDACTED]', $redacted->context['passhash_algo']);
        $this->assertSame('[REDACTED]', $redacted->context['user_secret']);
    }

    public function test_case_insensitive_key_match_redacts(): void
    {
        $record = $this->makeRecord('test', [
            'Password' => 'SENTINEL_MIXED_CASE',
            'TOKEN' => 'SENTINEL_UPPER',
            'PassKey' => 'SENTINEL_PASCAL',
        ]);
        $redacted = $this->redactRecord($record);

        $this->assertSame('[REDACTED]', $redacted->context['Password']);
        $this->assertSame('[REDACTED]', $redacted->context['TOKEN']);
        $this->assertSame('[REDACTED]', $redacted->context['PassKey']);
    }

    public function test_non_sensitive_values_preserved(): void
    {
        $record = $this->makeRecord('user login: username=bob', [
            'username' => 'bob',
            'email' => 'bob@example.com',
            'ip' => '192.168.1.1',
            'action' => 'login',
        ]);
        $redacted = $this->redactRecord($record);

        $this->assertSame('user login: username=bob', $redacted->message);
        $this->assertSame('bob', $redacted->context['username']);
        $this->assertSame('bob@example.com', $redacted->context['email']);
        $this->assertSame('192.168.1.1', $redacted->context['ip']);
        $this->assertSame('login', $redacted->context['action']);
    }

    public function test_message_string_redacts_colon_separated_secret_values(): void
    {
        $record = $this->makeRecord(
            'mail body: Password: fake-mail-password secret: fake-reset-token',
            [],
        );
        $redacted = $this->redactRecord($record);

        $this->assertStringNotContainsString('fake-mail-password', $redacted->message);
        $this->assertStringNotContainsString('fake-reset-token', $redacted->message);
        $this->assertSame(
            'mail body: Password=[REDACTED] secret=[REDACTED]',
            $redacted->message,
        );
    }

    public function test_tap_callback_pushes_processor_to_monolog(): void
    {
        $monolog = new Logger('test', [new StreamHandler('php://memory')]);
        $illuminateLogger = new IlluminateLogger($monolog);

        $processorsBefore = count($monolog->getProcessors());
        ($this->redactor)($illuminateLogger);
        $processorsAfter = count($monolog->getProcessors());

        $this->assertGreaterThan($processorsBefore, $processorsAfter);
    }

    /**
     * Build a minimal Monolog LogRecord for testing.
     *
     * @param  array<string, mixed>  $context
     */
    private function makeRecord(string $message, array $context): LogRecord
    {
        return new LogRecord(
            new DateTimeImmutable(true),
            'test',
            Level::Info,
            $message,
            $context,
            [],
        );
    }

    /**
     * Run the redactor's processor on a record by extracting it
     * from a real Monolog instance via the public tap callback.
     */
    private function redactRecord(LogRecord $record): LogRecord
    {
        $testMonolog = new Logger('test');
        $illuminateLogger = new IlluminateLogger($testMonolog);
        ($this->redactor)($illuminateLogger);

        $processors = $testMonolog->getProcessors();
        $this->assertNotEmpty($processors);

        return $processors[0]($record);
    }
}
