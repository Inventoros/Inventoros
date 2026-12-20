<?php

declare(strict_types=1);

namespace Tests\Feature\Architecture;

use App\Compatibility\ClassNames;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * Who may use whom (see docs/architecture/domains.md).
 *
 * Dependencies that exist today are listed in domain-dependencies.json. A new
 * one fails here, and so does an entry that is no longer needed, so the list
 * only shrinks. Regenerate it with UPDATE_DOMAIN_DEPENDENCIES=1.
 */
final class DomainBoundariesTest extends TestCase
{
    private const BASELINE = __DIR__.'/domain-dependencies.json';

    /**
     * Domains a higher one builds on. Anyone may use these.
     */
    private const FOUNDATIONS = ['Organizations', 'Platform', 'Currency'];

    /**
     * What each domain may use, besides the foundations.
     */
    private const ALLOWED = [
        'Organizations' => [],
        'Platform' => ['Organizations'],
        'Currency' => ['Organizations', 'Platform'],
        'Documents' => [],
        'Notifications' => ['Documents'],
        'Approvals' => ['Notifications'],
        'Catalog' => [],
        'Stock' => ['Catalog', 'Approvals', 'Notifications'],
        'Purchasing' => ['Catalog', 'Stock', 'Approvals', 'Notifications', 'Documents'],
        'Manufacturing' => ['Catalog', 'Stock', 'Notifications'],
        'Sales' => ['Catalog', 'Stock', 'Approvals', 'Notifications', 'Documents'],
        'Fulfillment' => ['Catalog', 'Stock', 'Sales', 'Notifications', 'Documents'],
        'Scanning' => ['Catalog', 'Stock', 'Purchasing', 'Sales', 'Fulfillment', 'Approvals', 'Notifications', 'Documents'],
        'Reporting' => ['Catalog', 'Stock', 'Purchasing', 'Manufacturing', 'Sales', 'Fulfillment', 'Approvals', 'Notifications', 'Documents'],
    ];

    /**
     * The ways into the application. They call domains, never the reverse.
     */
    private const ENTRY_POINTS = ['Http', 'GraphQL', 'Mcp', 'Console'];

    public function test_every_domain_is_described(): void
    {
        $domains = array_map('basename', File::directories(app_path('Domains')));
        sort($domains);
        $described = array_keys(self::ALLOWED);
        sort($described);

        $this->assertSame($domains, $described);

        $documentation = (string) file_get_contents(base_path('docs/architecture/domains.md'));
        foreach ($domains as $domain) {
            $this->assertStringContainsString("**{$domain}**", $documentation);
        }
    }

    public function test_domains_only_use_what_they_may(): void
    {
        $found = [];

        foreach ($this->sources('Domains') as $class => $references) {
            $domain = explode('\\', $class)[2];

            foreach ($references as $reference) {
                $parts = explode('\\', $reference);

                if ($parts[1] === 'Domains') {
                    $used = $parts[2];
                    if ($used === $domain || in_array($used, self::FOUNDATIONS, true) && ! in_array($domain, self::FOUNDATIONS, true)
                        || in_array($used, self::ALLOWED[$domain] ?? [], true)) {
                        continue;
                    }
                    $found["{$domain} -> {$used}"][] = "{$class} uses {$reference}";
                } elseif (in_array($parts[1], self::ENTRY_POINTS, true)) {
                    $found["{$domain} -> {$parts[1]}"][] = "{$class} uses {$reference}";
                }
            }
        }

        foreach ($found as &$uses) {
            $uses = array_values(array_unique($uses));
            sort($uses);
        }
        unset($uses);
        ksort($found);

        if (getenv('UPDATE_DOMAIN_DEPENDENCIES')) {
            file_put_contents(self::BASELINE, json_encode($found, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
        }

        $known = json_decode((string) file_get_contents(self::BASELINE), true);
        $flat = fn (array $groups): array => array_merge([], ...array_values($groups));

        $this->assertSame([], array_values(array_diff($flat($found), $flat($known))), 'New dependencies a domain may not have.');
        $this->assertSame([], array_values(array_diff($flat($known), $flat($found))), 'No longer needed: remove them from domain-dependencies.json.');
    }

    public function test_core_code_uses_the_current_class_names(): void
    {
        $previous = array_flip(ClassNames::all());
        $stale = [];

        foreach (['Domains', 'Jobs', 'Mail', 'Notifications', 'Http', 'GraphQL', 'Mcp', 'Console', 'Providers', 'Support', 'Services', 'Facades'] as $layer) {
            foreach ($this->sources($layer) as $class => $references) {
                foreach ($references as $reference) {
                    if (isset($previous[$reference])) {
                        $stale[] = "{$class} uses {$reference}";
                    }
                }
            }
        }

        $this->assertSame([], $stale);
    }

    /**
     * App classes each class under app/{layer} imports or names in full.
     *
     * @return iterable<string, list<string>>
     */
    private function sources(string $layer): iterable
    {
        foreach (File::allFiles(app_path($layer)) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            $code = '';
            foreach (\PhpToken::tokenize($file->getContents()) as $token) {
                $code .= $token->is([T_COMMENT, T_DOC_COMMENT, T_CONSTANT_ENCAPSED_STRING]) ? ' ' : $token->text;
            }

            preg_match_all('/(?<![\w\\\\])\\\\?(App(?:\\\\\w+)+)/', (string) preg_replace('/^namespace .*;$/m', '', $code), $matches);

            yield 'App\\'.str_replace('/', '\\', $layer.'/'.str_replace('\\', '/', substr($file->getRelativePathname(), 0, -4)))
                => array_values(array_unique($matches[1]));
        }
    }
}
