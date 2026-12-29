<?php

namespace Tests\Feature;

use App\Mail\QuoteSubmissionMail;
use App\ShipaQuery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Client, 30 Dec 2026: the public forms that ask for a phone number carry an optional SMS
 * opt-in checkbox with the text-message registration wording. It must be unticked by default
 * and never required, and the staff notification email says whether the customer ticked it.
 * Read-only: renders pages and the mailable, writes nothing to hello_devtest.
 */
class SmsConsentCheckboxTest extends TestCase
{
    public static function formPages(): array
    {
        return [
            'contact us'      => ['/contact_us'],
            'faq contact'     => ['/faq'],
            'car quote'       => ['/Quote-Request?type=Car'],
            'freight quote'   => ['/Quote-Request?type=Dryvan'],
            'heavy quote'     => ['/Quote-Request?type=Heavy%20Equipment'],
        ];
    }

    #[DataProvider('formPages')]
    public function test_form_has_an_optional_unticked_sms_opt_in(string $url): void
    {
        $html = $this->get($url)->assertOk()->getContent();

        $this->assertSame(1, preg_match('/<input type="checkbox" name="sms_consent"[^>]*>/', $html, $m), 'checkbox missing');
        $this->assertStringNotContainsString('checked', $m[0], 'must be unticked by default');
        $this->assertStringNotContainsString('required', $m[0], 'must stay optional');
        $this->assertStringContainsString('consenting to be contacted by SMS text message from Hello Transport', $html);
        $this->assertStringContainsString('You can reply STOP to opt-out of further messaging.', $html);
        $this->assertStringContainsString('/Privacy-Policy" target="_blank"', $html);
        $this->assertStringContainsString('/terms-conditions" target="_blank"', $html);
        $this->assertStringNotContainsString('[Brand Name]', $html);
    }

    public function test_staff_email_reports_the_choice_and_customer_email_does_not(): void
    {
        $lead = new ShipaQuery(['oname' => 'Test Lead', 'oemail' => 'lead@example.com', 'ophone' => '3105550100']);

        $this->assertStringContainsString('Yes, ticked the SMS opt-in box', (new QuoteSubmissionMail($lead, 'company', true))->render());
        $this->assertStringContainsString('No, do not send text messages', (new QuoteSubmissionMail($lead, 'company', false))->render());
        $this->assertStringNotContainsString('SMS consent:', (new QuoteSubmissionMail($lead, 'customer', true))->render());
        $this->assertStringNotContainsString('SMS consent:', (new QuoteSubmissionMail($lead, 'company'))->render());
    }
}
