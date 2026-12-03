<?php

declare(strict_types=1);

namespace ArchIM\Catalog;

use ArchIM\Messaging\MessageHeaders;
use Ecotone\Messaging\Attribute\Asynchronous;
use Ecotone\Messaging\Attribute\Deduplicated;
use Ecotone\Modelling\Attribute\Distributed;
use Ecotone\Modelling\Attribute\EventHandler;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Catalog's boundary as seen from the other packages of the monorepo (their `src/` and `tests/`): another module may
 * subscribe only to Catalog's public events, never to one of its private event names. A subscription by name is a string,
 * which `phparkitect.php` cannot see; the rules on classes another package may use are there. Catalog's runtime package
 * (`catalog-app`) is exempt.
 *
 * Inside Catalog: every handler of another module's public event receives it as another deployment does
 * (module-conventions.md): over the Distributed Bus, deduplicated by the public event id, on one of Catalog's own
 * channels. A test publishing on the local bus reaches the handler without `#[Distributed]`, so the rule is checked here.
 */
final class ArchitectureTest extends TestCase
{
    private const string PACKAGES = __DIR__ . '/../..';


    /** A subscription by name to a Catalog event that is not a public one, by the named or the first positional argument. */
    private const string PRIVATE_SUBSCRIPTION = '/(?:listenTo:\s*|EventHandler\(\s*)[\'"]catalog\.[^\'"]*[\'"]/';

    #[Test]
    public function other_packages_subscribe_only_to_public_events_of_catalog(): void
    {
        self::assertSame([], $this->violations(self::PRIVATE_SUBSCRIPTION), 'Private events of Catalog subscribed to outside Catalog');
    }

    #[Test]
    public function catalog_receives_other_modules_public_events_over_the_distributed_bus_deduplicated_on_its_own_channel(): void
    {
        $handlers = 0;
        $violations = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(__DIR__ . '/../src', \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $class = __NAMESPACE__ . str_replace(['/', '.php'], ['\\', ''], substr($file->getPathname(), \strlen(__DIR__ . '/../src')));
            if (!class_exists($class)) {
                continue;
            }
            foreach (self::foreignEventHandlers(new \ReflectionClass($class)) as $method) {
                ++$handlers;
                array_push($violations, ...self::receptionViolations($method));
            }
        }

        self::assertGreaterThan(0, $handlers, 'Catalog follows Product\'s definitions');
        self::assertSame([], $violations);
    }

    #[Test]
    public function the_rule_recognises_a_handler_received_otherwise(): void
    {
        $fixture = new class {
            #[EventHandler(listenTo: 'public.product.product_type_withdrawn', endpointId: 'fixture.local')]
            public function local(array $payload): void {}

            #[Distributed]
            #[Deduplicated(trackingName: 'fixture.by_message_id')]
            #[Asynchronous('product.inbox')]
            #[EventHandler(listenTo: 'public.product.product_type_withdrawn', endpointId: 'fixture.foreign_channel')]
            public function foreignChannel(array $payload): void {}

            #[Distributed]
            #[Deduplicated(MessageHeaders::PUBLIC_EVENT_ID, trackingName: 'fixture.received')]
            #[Asynchronous('catalog.product_events')]
            #[EventHandler(listenTo: 'public.product.product_type_withdrawn', endpointId: 'fixture.received')]
            public function received(array $payload): void {}

            #[EventHandler(listenTo: 'public.catalog.catalog_entry_withdrawn', endpointId: 'fixture.own')]
            public function own(array $payload): void {}
        };

        $violations = [];
        foreach (self::foreignEventHandlers(new \ReflectionObject($fixture)) as $method) {
            $violations[$method->getName()] = self::receptionViolations($method);
        }

        self::assertSame(['local', 'foreignChannel', 'received'], array_keys($violations), 'Catalog\'s own public events are not received from another module');
        self::assertCount(3, $violations['local']);
        self::assertCount(2, $violations['foreignChannel']);
        self::assertSame([], $violations['received']);
    }

    /** @return list<\ReflectionMethod> handlers subscribed to a public event of another module */
    private static function foreignEventHandlers(\ReflectionClass $class): array
    {
        $handlers = [];
        foreach ($class->getMethods() as $method) {
            foreach ($method->getAttributes(EventHandler::class) as $attribute) {
                $listenTo = $attribute->newInstance()->getListenTo();
                if (str_starts_with($listenTo, 'public.') && !str_starts_with($listenTo, 'public.catalog.')) {
                    $handlers[] = $method;
                }
            }
        }

        return $handlers;
    }

    /** @return list<string> */
    private static function receptionViolations(\ReflectionMethod $method): array
    {
        $where = $method->getDeclaringClass()->getName() . '::' . $method->getName();
        $violations = [];
        if ($method->getAttributes(Distributed::class) === []) {
            $violations[] = $where . ' is not #[Distributed]';
        }
        $deduplicated = $method->getAttributes(Deduplicated::class)[0] ?? null;
        if ($deduplicated?->newInstance()->getDeduplicationHeaderName() !== MessageHeaders::PUBLIC_EVENT_ID) {
            $violations[] = $where . ' is not #[Deduplicated] by ' . MessageHeaders::PUBLIC_EVENT_ID;
        }
        $asynchronous = $method->getAttributes(Asynchronous::class)[0] ?? null;
        $channels = (array) ($asynchronous?->newInstance()->getChannelName() ?? []);
        if ($channels === [] || array_filter($channels, static fn(string $channel): bool => !str_starts_with($channel, 'catalog.')) !== []) {
            $violations[] = $where . ' is not #[Asynchronous] on a channel of Catalog';
        }

        return $violations;
    }

    #[Test]
    #[DataProvider('references_provider')]
    public function the_rule_recognises_subscriptions_to_private_names(string $pattern, string $code, bool $violation): void
    {
        self::assertSame($violation ? 1 : 0, preg_match($pattern, $code));
    }

    /** @return iterable<string, array{string, string, bool}> */
    public static function references_provider(): iterable
    {
        yield 'private name' => [self::PRIVATE_SUBSCRIPTION, "#[EventHandler(listenTo: 'catalog.entry_published')]", true];
        yield 'private name, positional' => [self::PRIVATE_SUBSCRIPTION, "#[EventHandler('catalog.entry_published')]", true];
        yield 'public name, positional' => [self::PRIVATE_SUBSCRIPTION, "#[EventHandler('public.catalog.catalog_entry_published')]", false];
        yield 'public name' => [self::PRIVATE_SUBSCRIPTION, "#[EventHandler(listenTo: 'public.catalog.catalog_entry_published')]", false];
    }

    /** @return list<string> "package/dir/file: match" for every match of the pattern outside Catalog */
    private function violations(string $pattern): array
    {
        $violations = [];
        foreach (glob(self::PACKAGES . '/*/{src,tests}', \GLOB_ONLYDIR | \GLOB_BRACE) ?: [] as $directory) {
            if (\in_array(basename(\dirname($directory)), ['catalog', 'catalog-app'], true)) {
                continue;
            }
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS)) as $file) {
                if ($file->getExtension() !== 'php') {
                    continue;
                }
                preg_match_all($pattern, (string) file_get_contents($file->getPathname()), $matches);
                foreach (array_unique($matches[0]) as $match) {
                    $violations[] = basename(\dirname($directory)) . '/' . basename($directory) . '/' . $file->getFilename() . ': ' . $match;
                }
            }
        }

        return $violations;
    }
}
