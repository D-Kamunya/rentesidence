<?php

namespace Tests\Feature\Mail;

use App\Mail\CustomMail;
use Tests\TestCase;

/**
 * Owner-written mail goes out on the platform's sending domain, so it must be attributed to the
 * owner (never read as the platform's own words) and must not carry owner-supplied HTML.
 */
class OwnerMailAttributionTest extends TestCase
{
    private function ownerMail(string $plain): CustomMail
    {
        return new CustomMail([
            'subject' => 'Water outage Saturday',
            'message' => nl2br(e($plain)),
            'sender'  => ['name' => 'Jane Landlord', 'email' => 'jane@example.com', 'ref' => 'O7-202611281200'],
        ]);
    }

    /** @test */
    public function owner_mail_names_the_owner_and_replies_go_to_them(): void
    {
        config(['mail.from.address' => 'noreply@centresidence.test']);
        $mail = $this->ownerMail('Hello')->build();

        $this->assertSame('noreply@centresidence.test', $mail->from[0]['address'], 'envelope stays on our domain (SPF/DKIM)');
        $this->assertStringStartsWith('Jane Landlord via ', $mail->from[0]['name']);
        $this->assertSame('jane@example.com', $mail->replyTo[0]['address']);
    }

    /** @test */
    public function owner_mail_carries_the_authorship_footer_and_escapes_markup(): void
    {
        $html = $this->ownerMail("Pay here <a href=\"http://evil.test\">now</a>\n<script>x</script>")->render();

        $this->assertStringContainsString('This message was written and sent by Jane Landlord', $html);
        $this->assertStringContainsString('Report it to', $html);
        $this->assertStringNotContainsString('href="http://evil.test"', $html);
        $this->assertStringNotContainsString('<script>x</script>', $html);
    }

    /** @test */
    public function system_mail_without_a_sender_is_unchanged(): void
    {
        $mail = (new CustomMail(['subject' => 'Receipt', 'message' => '<b>Paid</b>']))->build();

        $this->assertEmpty($mail->replyTo);
        $this->assertStringNotContainsString('written and sent by', $mail->render());
    }
}
