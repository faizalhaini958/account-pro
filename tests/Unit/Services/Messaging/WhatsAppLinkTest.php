<?php

namespace Tests\Unit\Services\Messaging;

use App\Models\Customer;
use App\Services\Messaging\WhatsAppLink;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** G2-01. Extends the app TestCase because building a Customer model needs the database resolver. */
class WhatsAppLinkTest extends TestCase
{
    public static function numbers(): array
    {
        return [
            'local mobile' => ['012-345 6789'],
            'international with spaces' => ['+60 12 345 6789'],
            'country code without plus' => ['60123456789'],
        ];
    }

    #[DataProvider('numbers')]
    public function test_numbers_become_digits_only(string $number): void
    {
        $this->assertSame('https://wa.me/60123456789?text=Hi', WhatsAppLink::to($number, 'Hi'));
    }

    public function test_text_is_url_encoded(): void
    {
        $text = "Salam Ali & Abu, invois #INV-0001 = RM 1,234.50?\r\nLihat: https://example.my/d/abc?x=1 🙏";

        $url = WhatsAppLink::to('0123456789', $text);

        $this->assertStringStartsWith('https://wa.me/60123456789?text=', $url);
        $query = substr($url, strlen('https://wa.me/60123456789?text='));
        $this->assertStringNotContainsString(' ', $query);
        $this->assertStringNotContainsString('+', $query);
        $this->assertStringContainsString('%26', $query);   // &
        $this->assertStringContainsString('%23', $query);   // #
        $this->assertStringContainsString('%0A', $query);   // newline
        $this->assertStringNotContainsString('%0D', $query); // \r\n becomes \n
        $this->assertSame(str_replace("\r\n", "\n", $text), rawurldecode($query));
    }

    public function test_no_usable_number_lets_the_user_choose_in_whatsapp(): void
    {
        $this->assertSame('https://wa.me/?text=Hi', WhatsAppLink::to(null, 'Hi'));
        $this->assertSame('https://wa.me/?text=Hi', WhatsAppLink::to('', 'Hi'));
        $this->assertSame('https://wa.me/?text=Hi', WhatsAppLink::to('12345', 'Hi'));
    }

    public function test_customer_mobile_comes_before_the_office_phone(): void
    {
        $customer = new Customer(['phone' => '03-1234 5678', 'mobile' => '019-876 5432']);
        $this->assertSame('+60198765432', WhatsAppLink::numberFor($customer));
        $this->assertSame('https://wa.me/60198765432?text=Hi', WhatsAppLink::forCustomer($customer, 'Hi'));

        $customer->mobile = 'tiada';
        $this->assertSame('+60312345678', WhatsAppLink::numberFor($customer));

        $customer->phone = null;
        $this->assertNull(WhatsAppLink::numberFor($customer));
        $this->assertSame('https://wa.me/?text=Hi', WhatsAppLink::forCustomer($customer, 'Hi'));
    }
}
