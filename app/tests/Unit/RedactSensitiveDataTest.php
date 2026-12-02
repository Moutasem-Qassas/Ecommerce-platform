<?php

namespace Tests\Unit;

use App\Modules\Shared\Logging\RedactSensitiveData;
use DateTimeImmutable;
use Monolog\Level;
use Monolog\LogRecord;
use PHPUnit\Framework\TestCase;

class RedactSensitiveDataTest extends TestCase
{
    private function process(string $message, array $context = []): LogRecord
    {
        $record = new LogRecord(new DateTimeImmutable(), 'test', Level::Info, $message, $context);

        return (new RedactSensitiveData())($record);
    }

    public function test_sensitive_keys_are_masked_at_any_depth(): void
    {
        $record = $this->process('login', [
            'email' => 'sara@test.com',
            'password' => 'secret123',
            'headers' => ['Authorization' => 'Bearer abc.def.ghi', 'Accept' => 'application/json'],
            'access_token' => 'xyz',
        ]);

        $this->assertSame('sara@test.com', $record->context['email']);
        $this->assertSame(RedactSensitiveData::MASK, $record->context['password']);
        $this->assertSame(RedactSensitiveData::MASK, $record->context['headers']['Authorization']);
        $this->assertSame('application/json', $record->context['headers']['Accept']);
        $this->assertSame(RedactSensitiveData::MASK, $record->context['access_token']);
    }

    public function test_secrets_inside_text_are_masked(): void
    {
        $jwt = 'eyJhbGciOiJSUzI1NiJ9.eyJzdWIiOiIxIn0.c2lnbmF0dXJl';
        $record = $this->process("retry with Bearer {$jwt} and password=secret123", ['note' => "token: {$jwt}"]);

        $this->assertStringNotContainsString($jwt, $record->message);
        $this->assertStringNotContainsString('secret123', $record->message);
        $this->assertStringNotContainsString($jwt, $record->context['note']);
    }

    public function test_ordinary_data_is_left_alone(): void
    {
        $record = $this->process('order confirmed', ['order_id' => 200040, 'correlation_id' => 'a1b2c3d4-e5f6']);

        $this->assertSame('order confirmed', $record->message);
        $this->assertSame(200040, $record->context['order_id']);
        $this->assertSame('a1b2c3d4-e5f6', $record->context['correlation_id']);
    }
}
