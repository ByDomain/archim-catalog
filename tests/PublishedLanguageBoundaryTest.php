<?php

declare(strict_types=1);

namespace ArchIM\Catalog;

use ArchIM\Messaging\PublicEvent;
use Ecotone\Dbal\DbalTransaction\DbalTransaction;
use Ecotone\Messaging\Attribute\BusinessMethod;
use Ecotone\Modelling\Attribute\EventSourcingHandler;
use Ecotone\Modelling\Attribute\NamedEvent;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Published language of Catalog (docs/knowledge-base/engineering/module-conventions.md): what other code may use.
 * Private event-sourcing events stay in `Catalog\Event`, public events in `PublishedLanguage\PublicEvent`. The read side
 * (`ReadModel`) follows the same rule.
 *
 * What depends on what (published language, read side, private events) is checked by `phparkitect.php`; this test
 * keeps the rules on names, on aggregates and on gateways: every interface with a `#[BusinessMethod]`, wherever it
 * is and however it is named, runs in a database transaction (method attributes are beyond a namespace rule).
 */
final class PublishedLanguageBoundaryTest extends TestCase
{
    private const string SRC = __DIR__ . '/../src';

    #[Test]
    public function private_events_live_outside_the_published_language_under_a_private_name(): void
    {
        $violations = [];
        foreach ($this->classes(self::SRC) as $class) {
            $named = $class->getAttributes(NamedEvent::class);
            if ($named === []) {
                continue;
            }
            $name = $named[0]->newInstance()->getName();
            if ($class->getNamespaceName() !== __NAMESPACE__ . '\\Event') {
                $violations[] = $class->getName() . ' is a stored event outside Catalog\\Event';
            }
            if (str_starts_with($name, PublicEvent::ROUTING_PREFIX)) {
                $violations[] = $class->getName() . ' has a public name ' . $name;
            }
            if ($class->implementsInterface(PublicEvent::class)) {
                $violations[] = $class->getName() . ' is both stored and public';
            }
        }

        self::assertSame([], $violations);
    }

    #[Test]
    public function public_events_are_well_named_unique_and_never_stored(): void
    {
        $names = [];
        foreach ($this->classes(self::SRC . '/PublishedLanguage/PublicEvent') as $class) {
            self::assertTrue($class->implementsInterface(PublicEvent::class), $class->getName() . ' must implement PublicEvent');
            self::assertSame([], $class->getAttributes(NamedEvent::class), $class->getName() . ' must not be a stored event');
            /** @var class-string<PublicEvent> $name */
            $name = $class->getName();
            $names[] = $name::publicName();
            self::assertMatchesRegularExpression('/^public\.catalog\.[a-z]+(_[a-z]+)*$/', $name::publicName());
        }

        self::assertNotEmpty($names);
        self::assertSame($names, array_unique($names), 'public names must be unique');
    }

    #[Test]
    public function aggregates_never_apply_public_events(): void
    {
        $violations = [];
        foreach ($this->classes(self::SRC) as $class) {
            foreach ($class->getMethods() as $method) {
                if ($method->getAttributes(EventSourcingHandler::class) === []) {
                    continue;
                }
                $type = $method->getParameters()[0]->getType();
                if ($type instanceof \ReflectionNamedType && is_a($type->getName(), PublicEvent::class, true)) {
                    $violations[] = $class->getName() . '::' . $method->getName();
                }
            }
        }

        self::assertSame([], $violations);
    }

    #[Test]
    public function every_gateway_runs_in_a_database_transaction(): void
    {
        $gateways = array_filter(
            $this->classes(self::SRC),
            static fn(\ReflectionClass $class): bool => $class->isInterface() && array_any($class->getMethods(), static fn(\ReflectionMethod $method): bool => $method->getAttributes(BusinessMethod::class) !== []),
        );

        self::assertNotEmpty($gateways);
        foreach ($gateways as $gateway) {
            self::assertNotSame([], $gateway->getAttributes(DbalTransaction::class), $gateway->getName() . ' bypasses the command bus transaction; mark it #[DbalTransaction]');
        }
    }

    /** @return list<string> */
    private function files(string $directory): array
    {
        $files = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() === 'php') {
                $files[] = $file->getPathname();
            }
        }
        sort($files);

        return $files;
    }

    /** @return list<\ReflectionClass<object>> */
    private function classes(string $directory): array
    {
        $root = realpath(self::SRC);
        $classes = [];
        foreach ($this->files($directory) as $file) {
            $relative = substr((string) realpath($file), \strlen((string) $root) + 1, -4);
            $class = __NAMESPACE__ . '\\' . str_replace('/', '\\', $relative);
            if (class_exists($class) || interface_exists($class) || trait_exists($class) || enum_exists($class)) {
                $classes[] = new \ReflectionClass($class);
            }
        }

        return $classes;
    }
}
