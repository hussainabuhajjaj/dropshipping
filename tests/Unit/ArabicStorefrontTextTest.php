<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Support\SearchText;
use App\Support\VariantLabel;
use Tests\TestCase;

class ArabicStorefrontTextTest extends TestCase
{
    public function test_search_text_keeps_arabic_and_folds_spelling_variants(): void
    {
        $this->assertSame('شنطه حمراء robe ete', SearchText::normalize('الشَّنطة، حمراء Robe été!'));
        $this->assertSame(SearchText::normalize('الوان'), SearchText::normalize('ألوان'));
        $this->assertSame('-red', SearchText::normalize('-Red', keepOperators: true));
    }

    public function test_sizes_and_colours_show_in_arabic_and_unknown_words_stay(): void
    {
        $this->assertSame('أبيض / S', VariantLabel::arabic('White-S'));
        $this->assertSame('ZX991-S', VariantLabel::arabic('ZX991-S'));

        app()->setLocale('fr');
        $this->assertSame('White-S', VariantLabel::display('White-S'));
    }

    public function test_option_map_covers_parts_and_keeps_same_named_colours_apart(): void
    {
        $map = VariantLabel::map([['Option' => 'Gray-S'], ['Option' => 'Grey-S'], null]);

        $this->assertSame('رمادي', $map['Gray']);
        $this->assertSame('رمادي (Grey)', $map['Grey']);
        $this->assertArrayNotHasKey('S', $map);
    }
}
