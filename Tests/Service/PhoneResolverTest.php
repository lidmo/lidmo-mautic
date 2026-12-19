<?php

declare(strict_types=1);

namespace MauticPlugin\LidmoWhatsAppBundle\Tests\Service;

use Mautic\LeadBundle\Entity\Lead;
use MauticPlugin\LidmoWhatsAppBundle\Service\PhoneResolver;
use PHPUnit\Framework\TestCase;

final class PhoneResolverTest extends TestCase
{
    /**
     * @param array<string, string> $values
     */
    private function lead(array $values): Lead
    {
        $fields = [];
        foreach ($values as $alias => $value) {
            $fields[$alias] = ['value' => $value, 'alias' => $alias, 'type' => 'text'];
        }
        $lead = new Lead();
        $lead->setFields(['core' => $fields]);

        return $lead;
    }

    public function testResolvesToE164WithDefaultRegion(): void
    {
        self::assertSame('+5511987654321', (new PhoneResolver())->resolve($this->lead(['mobile' => '(11) 98765-4321']), 'BR'));
    }

    public function testPrefersMobileOverPhoneAndFallsBack(): void
    {
        $resolver = new PhoneResolver();
        self::assertSame('+5511987654321', $resolver->resolve($this->lead(['mobile' => '11987654321', 'phone' => '1133334444']), 'BR'));
        self::assertSame('+551133334444', $resolver->resolve($this->lead(['phone' => '1133334444']), 'BR'));
    }

    public function testBsuidPassthrough(): void
    {
        self::assertSame('US.13491208655302741918', (new PhoneResolver())->resolve($this->lead(['mobile' => 'US.13491208655302741918']), 'BR'));
    }

    public function testNoPhoneReturnsNull(): void
    {
        self::assertNull((new PhoneResolver())->resolve($this->lead([]), 'BR'));
        self::assertNull((new PhoneResolver())->resolve($this->lead(['mobile' => 'not a phone']), 'BR'));
    }
}
