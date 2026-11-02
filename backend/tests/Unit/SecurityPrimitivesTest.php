<?php

namespace Tests\Unit;

use App\Support\Auth\PasswordPolicy;
use App\Support\Auth\Totp;
use App\Support\Organizations\BrandColor;
use Tests\TestCase;

class SecurityPrimitivesTest extends TestCase
{
    public function test_totp_matches_the_rfc_6238_reference_value(): void
    {
        // Clave de la RFC: "12345678901234567890" en base32; a los 59 s el código de 8 dígitos es 94287082.
        $this->assertSame('287082', Totp::code('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', intdiv(59, 30)));
    }

    public function test_a_totp_code_cannot_be_reused(): void
    {
        $secret = Totp::secret();
        $step = intdiv(time(), 30);
        $used = Totp::verify($secret, Totp::code($secret, $step));

        $this->assertSame($step, $used);
        $this->assertNull(Totp::verify($secret, Totp::code($secret, $step), $used));
    }

    public function test_password_policy(): void
    {
        $this->assertNotNull(PasswordPolicy::problem('corta', 12));
        $this->assertNotNull(PasswordPolicy::problem('Password1234', 12));
        $this->assertNotNull(PasswordPolicy::problem('aaaaaaaaaaaaaa', 12));
        $this->assertNotNull(PasswordPolicy::problem('carla.mendoza-2026', 12, 'carla.mendoza@gsc.test'));
        $this->assertNull(PasswordPolicy::problem('Cielo-azul-de-Paracas-77', 12, 'carla@gsc.test', 'Carla Mendoza'));
    }

    public function test_brand_color_is_darkened_until_white_text_is_readable(): void
    {
        $this->assertSame('#0A3A73', BrandColor::readable('#0A3A73'));
        $this->assertGreaterThanOrEqual(4.5, BrandColor::contrastWithWhite(BrandColor::readable('#FFE066')));
        $this->assertSame('#1D4F91', BrandColor::readable('nada'));
    }
}
