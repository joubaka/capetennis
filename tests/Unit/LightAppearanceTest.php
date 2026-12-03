<?php

namespace Tests\Unit;

use App\Helpers\Helpers;
use Tests\TestCase;

class LightAppearanceTest extends TestCase
{
    public function test_legacy_dark_configuration_cannot_change_the_application_appearance(): void
    {
        config()->set('custom.custom.myStyle', 'dark');
        config()->set('custom.custom.myTheme', 'theme-semi-dark');
        config()->set('custom.custom.hasCustomizer', true);
        config()->set('custom.custom.displayCustomizer', true);

        $classes = Helpers::appClasses();

        $this->assertSame('light', $classes['style']);
        $this->assertSame('theme-default', $classes['theme']);
        $this->assertFalse($classes['hasCustomizer']);
        $this->assertSame('false', $classes['displayCustomizer']);
    }
}
