<?php

namespace Tests\Feature;

use App\AutoOrder;
use App\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Client, 26 Dec 2026: customer-facing pages must show Hello Transport.
 *  - The printed order summary showed "ShipA1-Transportation Company", a Hunt Valley address and
 *    a ShipA1 phone number.
 *  - The booking form's browser tab read "PAYMENT | WashintonAgent".
 * Test order matters: the booking page's function partial declares get_role() without a
 * function_exists() guard, so it must load before the print summary's guarded copy.
 * Runs on the local hello_devtest copy with one temporary order, removed afterwards.
 */
class CustomerFacingHelloBrandTest extends TestCase
{
    private ?int $orderId = null;

    protected function tearDown(): void
    {
        if ($this->orderId) {
            DB::table('order')->where('id', $this->orderId)->delete();
        }
        parent::tearDown();
    }

    private function anyOrder(): AutoOrder
    {
        $this->orderId = DB::table('order')->insertGetId([
            'ymk' => '2015 Toyota Camry', 'condition' => '1', 'type' => 'Open',
            'originzsc' => 'Schenectady,NY,12345', 'destinationzsc' => 'Baltimore,MD,21230',
            'payment' => 1200, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return AutoOrder::findOrFail($this->orderId);
    }

    public function test_booking_form_tab_says_hello_transport(): void
    {
        $_SERVER['REMOTE_ADDR'] = '203.0.113.5'; // the page prints the visitor IP from $_SERVER
        $order = $this->anyOrder();
        $userId = (int) ($order->order_taker_id ?: DB::table('user')->min('id'));

        $html = $this->get('/email_order/' . base64_encode((string) $order->id) . '/' . base64_encode((string) $userId))
            ->assertOk()
            ->getContent();

        $this->assertMatchesRegularExpression('#<title>\s*PAYMENT\s*\|\s*Hello Transport</title>#', $html);
        $this->assertStringNotContainsString('| WashintonAgent</title>', $html);
    }

    public function test_print_summary_shows_hello_transport_details(): void
    {
        $user = User::query()->where('deleted', 0)->orderBy('id')->first();
        $order = $this->anyOrder();

        // Same view and data as NewQuote@print_report, served from a bare test route so the
        // portal's login, NDA and device checks don't get in the way (the footer needs a route).
        Route::get('/_test/print_report/{id}', fn ($id) => view('main.phone_quote.report.print_report', [
            'data' => AutoOrder::find($id), 'ip' => '', 'userid' => $user->id,
        ]))->name('test.print_report');

        $html = $this->actingAs($user)->get('/_test/print_report/' . $order->id)->assertOk()->getContent();

        $this->assertStringContainsString('Hello Transport</h3>', $html);
        $this->assertStringContainsString('6340 Security Blvd Ste 100, Baltimore, MD 21207', $html);
        $this->assertStringContainsString('Tel No: (904) 914-7339 | (310) 697-3710', $html);
        $this->assertStringNotContainsString('474-4721', $html);
        $this->assertStringContainsString('Email: info@hellotransport.com', $html);
        $this->assertStringNotContainsString('ShipA1-Transportation', $html);
        $this->assertStringNotContainsString('Hunt Valley', $html);
        $this->assertStringNotContainsString('489-2730', $html);
    }

    public function test_other_pages_keep_the_portal_name_in_the_tab(): void
    {
        $html = view('partials.mainsite_pages.head')->render();

        $this->assertStringContainsString(e(config('app.name')) . '</title>', $html);
    }
}
