<?php
/**
 * Tests for the hover style of a CMA menu group header (cma/assets/css/main.css).
 *
 * The hover only changed the background, which was too subtle. Icon, title and the
 * group arrow on the right turn blue on hover (--color-info); without hover the arrow
 * is white, like the title.
 *
 * Run with: php cma/tests/TestRunner.php MenuGroupHoverTest
 */

require_once __DIR__ . '/TestRunner.php';

class MenuGroupHoverTest extends TestCase
{
    private function css(): string
    {
        return (string) file_get_contents(__DIR__ . '/../assets/css/main.css');
    }

    private function colorOf(string $selector): string
    {
        $css = $this->css();
        $pattern = '/(?:^|,|\})\s*' . preg_quote($selector, '/') . '\s*(?:,[^{]*)?\{([^}]*)\}/m';
        if (!preg_match_all($pattern, $css, $m)) {
            return '';
        }
        $color = '';
        foreach ($m[1] as $body) {
            if (preg_match('/(?:^|;|\s)color:\s*([^;]+);/', $body, $c)) {
                $color = trim($c[1]);
            }
        }
        return $color;
    }

    private const BLAUW = 'var(--color-info, #077ab2)';

    public function testArrowIsWhiteLikeTheTitle(): void
    {
        $this->assertSame('#fff', $this->colorOf('.cma-menu-group-arrow'));
        $this->assertSame($this->colorOf('.cma-menu-group-title'), $this->colorOf('.cma-menu-group-arrow'));
    }

    public function testHoveredArrowIsBlue(): void
    {
        $this->assertSame(self::BLAUW, $this->colorOf('.cma-menu-group-header:hover .cma-menu-group-arrow'));
    }

    public function testHoveredIconIsBlue(): void
    {
        $this->assertSame(self::BLAUW, $this->colorOf('.cma-menu-group-header:hover .cma-menu-group-icon'));
    }

    public function testHoveredTitleIsBlue(): void
    {
        $this->assertSame(self::BLAUW, $this->colorOf('.cma-menu-group-header:hover .cma-menu-group-title'));
    }
}
