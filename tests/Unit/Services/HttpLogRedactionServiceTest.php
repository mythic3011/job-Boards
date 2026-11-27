<?php

namespace Tests\Unit\Services;

use App\Services\HttpLogRedactionService;
use Tests\TestCase;

class HttpLogRedactionServiceTest extends TestCase
{
    public function test_reset_password_path_token_and_email_query_are_redacted(): void
    {
        $redacted = (new HttpLogRedactionService())->redactUrl(
            'https://example.test/reset-password/raw-token?email=user@example.test&lang=en'
        );

        $this->assertIsString($redacted);
        $this->assertStringNotContainsString('raw-token', $redacted);
        $this->assertStringNotContainsString('user@example.test', $redacted);
        $this->assertStringContainsString('/reset-password/[REDACTED]', $redacted);
        $this->assertStringContainsString('lang=en', $redacted);
    }
}
