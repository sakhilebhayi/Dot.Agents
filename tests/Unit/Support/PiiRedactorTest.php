<?php

namespace Tests\Unit\Support;

use App\Support\PiiRedactor;
use PHPUnit\Framework\TestCase;

/** EA-2 D-02: common personal details are taken out before a conversation reaches the model provider. */
class PiiRedactorTest extends TestCase
{
    public function test_email_addresses_go(): void
    {
        $this->assertSame('Write to [email removed] today.', PiiRedactor::text('Write to thandi.m+orders@shop.co.za today.'));
    }

    public function test_south_african_and_international_phone_numbers_go(): void
    {
        foreach (['+27 82 123 4567', '082 123 4567', '0821234567', '(011) 123-4567', '+27821234567', '+44 20 7946 0958', '+1 415 555 2671'] as $number) {
            $this->assertSame('Call [phone number removed].', PiiRedactor::text("Call {$number}."), $number);
        }
    }

    public function test_a_south_african_id_number_goes(): void
    {
        $this->assertSame('ID [ID number removed] on file.', PiiRedactor::text('ID 8001015009087 on file.'));
    }

    public function test_card_like_numbers_go(): void
    {
        $this->assertSame('Card [card number removed].', PiiRedactor::text('Card 4111 1111 1111 1111.'));
        $this->assertSame('Card [card number removed].', PiiRedactor::text('Card 5500-0000-0000-0004.'));
    }

    public function test_ordinary_numbers_dates_and_prices_stay(): void
    {
        $text = 'Order 12345 on 2026-12-01 cost R 1 500.00, version 1.2.3, room 0123, 42 units.';

        $this->assertSame($text, PiiRedactor::text($text));
    }

    public function test_a_conversation_keeps_its_structure(): void
    {
        $messages = [
            ['role' => 'user', 'text' => 'Email sipho@example.com about 0821234567'],
            ['role' => 'assistant', 'text' => '', 'calls' => [['id' => 'call-1', 'name' => 'notify_member', 'arguments' => ['to' => 'sipho@example.com', 'count' => 3]]]],
            ['role' => 'tool', 'results' => [['id' => 'call-1', 'name' => 'notify_member', 'arguments' => ['to' => 'sipho@example.com'], 'content' => 'Sent to sipho@example.com']]],
        ];

        $redacted = PiiRedactor::messages($messages);

        $this->assertSame('Email [email removed] about [phone number removed]', $redacted[0]['text']);
        $this->assertSame(['id' => 'call-1', 'name' => 'notify_member', 'arguments' => ['to' => '[email removed]', 'count' => 3]], $redacted[1]['calls'][0]);
        $this->assertSame('tool', $redacted[2]['role']);
        $this->assertSame('call-1', $redacted[2]['results'][0]['id']);
        $this->assertSame('Sent to [email removed]', $redacted[2]['results'][0]['content']);
    }
}
