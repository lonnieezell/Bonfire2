<?php

namespace Tests\Users;

use Bonfire\Users\User;
use CodeIgniter\Config\Factories;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\TestCase;

/**
 * @internal
 */
final class UserDisplayNameTest extends TestCase
{
    protected function tearDown(): void
    {
        Factories::reset('config');

        parent::tearDown();
    }

    /**
     * @param list<string>         $templates
     * @param array<string, mixed> $attributes
     */
    #[DataProvider('provideItIsTheFirstTemplateThatRendersNonEmpty')]
    public function testItIsTheFirstTemplateThatRendersNonEmpty(array $templates, array $attributes, string $expected): void
    {
        config('Users')->displayName = $templates;

        $this->assertSame($expected, (new User($attributes))->displayName());
    }

    /**
     * @return iterable<string, array{list<string>, array<string, mixed>, string}>
     */
    public static function provideItIsTheFirstTemplateThatRendersNonEmpty(): iterable
    {
        $default = ['{first_name} {last_name}', '{username}'];

        yield 'full name' => [$default, ['first_name' => 'Ada', 'last_name' => 'Lovelace', 'username' => 'ada'], 'Ada Lovelace'];

        yield 'first name only' => [$default, ['first_name' => 'Ada', 'username' => 'ada'], 'Ada'];

        yield 'username only' => [$default, ['username' => 'ada'], 'ada'];

        yield 'no name at all' => [$default, [], ''];

        yield 'custom column' => [['{display_name}'], ['display_name' => 'Countess', 'username' => 'ada'], 'Countess'];

        yield 'custom column empty, falls back' => [['{display_name}', '{username}'], ['display_name' => '  ', 'username' => 'ada'], 'ada'];
    }
}
