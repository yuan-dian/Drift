<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\Routing;

use Drift\Routing\PageTransition;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class PageTransitionTest extends TestCase
{
    #[Test]
    public function testFadeIsDefaultAndNotScale(): void
    {
        $fade = PageTransition::fade();
        self::assertFalse($fade->isScale());
        self::assertSame(1.0, $fade->scaleFrom());
        self::assertTrue($fade->equals(PageTransition::fade()));
        self::assertFalse($fade->equals(PageTransition::scale()));
    }

    #[Test]
    public function testScaleCarriesStartFactor(): void
    {
        $scale = PageTransition::scale();
        self::assertTrue($scale->isScale());
        self::assertSame(0.96, $scale->scaleFrom());
        self::assertSame(0.9, PageTransition::scale(0.9)->scaleFrom());
        self::assertTrue($scale->equals(PageTransition::scale(0.96)));
        self::assertFalse($scale->equals(PageTransition::scale(0.9)));
    }

    #[Test]
    public function testSlideCarriesFractionAndDefaults(): void
    {
        $slide = PageTransition::slide();
        self::assertTrue($slide->isSlide());
        self::assertFalse($slide->isScale());
        self::assertSame(1.0, $slide->scaleFrom());
        self::assertSame(0.25, $slide->slideFraction());
        self::assertSame(0.5, PageTransition::slide(0.5)->slideFraction());
        self::assertTrue($slide->equals(PageTransition::slide(0.25)));
        self::assertFalse($slide->equals(PageTransition::slide(0.5)));
        self::assertFalse($slide->equals(PageTransition::fade()));
    }

    #[Test]
    public function testSlideRejectsOutOfRangeFraction(): void
    {
        foreach ([0.0, -0.1, 1.5] as $bad) {
            try {
                PageTransition::slide($bad);
                self::fail('slide(' . $bad . ') 应抛异常');
            } catch (\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function testScaleRejectsOutOfRangeStart(): void
    {
        foreach ([1.0, 0.0, -0.5, 1.5] as $bad) {
            try {
                PageTransition::scale($bad);
                self::fail('scale(' . $bad . ') 应抛异常');
            } catch (\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }
}
