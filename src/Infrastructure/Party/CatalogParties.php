<?php

declare(strict_types=1);

namespace ArchIM\Catalog\Infrastructure\Party;

use ArchIM\Catalog\Infrastructure\Config\CatalogConfig;
use ArchIM\Catalog\Infrastructure\Converter\StoredValues;
use ArchIM\Catalog\Infrastructure\ReadModel\ReadModelConnection;
use ArchIM\Messaging\MessageHeaders;
use Doctrine\DBAL\Connection;
use Ecotone\Messaging\Attribute\Asynchronous;
use Ecotone\Messaging\Attribute\Deduplicated;
use Ecotone\Modelling\Attribute\Distributed;
use Ecotone\Modelling\Attribute\EventHandler;
use Interop\Queue\ConnectionFactory;

/**
 * Catalog's own record of the names of parties (manufacturers, brand owners, importers shown on an offer), fed by Party's
 * public events on `catalog.party_events` (Distributed Bus, deduplicated by public id), an anti-corruption layer of its
 * own: of an organization its name for each use with its validity, one per use as in Party (a change of the name
 * replaces it), of a person the first and last name. Roles, identifiers and addresses stay in Party.
 *
 * A person's name is personal data: `public.party.personal_data_erased` erases Catalog's copy (ADR 0008), and only a
 * later fact (personal data given again) brings a name back. Each row keeps the version of the last fact applied, and an
 * older fact changes nothing, so the order of delivery does not matter. Parties registered before Catalog was deployed
 * arrive when Party re-publishes its history (ADR 0010).
 */
final readonly class CatalogParties
{
    public const string PARTIES = 'catalog_parties';
    public const string NAMES = 'catalog_organization_names';
    public const string PERSON_REGISTERED = 'public.party.person_registered';
    public const string PERSONAL_DATA_UPDATED = 'public.party.personal_data_updated';
    public const string PERSONAL_DATA_ERASED = 'public.party.personal_data_erased';
    public const string ORGANIZATION_REGISTERED = 'public.party.organization_registered';
    public const string ORGANIZATION_NAME_CHANGED = 'public.party.organization_name_changed';

    /**
     * SQL of the name of the party `%1$s` at the moment `%2$s` (for `sprintf`): of an organization its general name if
     * valid then, of a person the first and last name; null when unknown, not valid or erased.
     */
    public const string NAME_AT = 'COALESCE(
        (SELECT n.name FROM ' . self::NAMES . " n WHERE n.party_id = %1\$s AND n.use = 'general'
            AND (n.valid_from IS NULL OR n.valid_from <= %2\$s) AND (n.valid_to IS NULL OR %2\$s <= n.valid_to)),
        (SELECT p.person_name FROM " . self::PARTIES . ' p WHERE p.party_id = %1$s)
    )';

    public function __construct(private ConnectionFactory $connectionFactory) {}

    /** @param array<string, mixed> $payload */
    #[Distributed]
    #[Deduplicated(MessageHeaders::PUBLIC_EVENT_ID, trackingName: 'catalog.party.person_registered')]
    #[Asynchronous(CatalogConfig::PARTY_EVENTS)]
    #[EventHandler(listenTo: self::PERSON_REGISTERED, endpointId: 'catalog.party.person_registered')]
    public function whenPersonRegistered(array $payload): void
    {
        $this->personName($payload['id'], (int) $payload['version'], self::fullName($payload));
    }

    /** @param array<string, mixed> $payload */
    #[Distributed]
    #[Deduplicated(MessageHeaders::PUBLIC_EVENT_ID, trackingName: 'catalog.party.personal_data_updated')]
    #[Asynchronous(CatalogConfig::PARTY_EVENTS)]
    #[EventHandler(listenTo: self::PERSONAL_DATA_UPDATED, endpointId: 'catalog.party.personal_data_updated')]
    public function whenPersonalDataUpdated(array $payload): void
    {
        $this->personName($payload['id'], (int) $payload['version'], self::fullName($payload));
    }

    /** @param array<string, mixed> $payload */
    #[Distributed]
    #[Deduplicated(MessageHeaders::PUBLIC_EVENT_ID, trackingName: 'catalog.party.personal_data_erased')]
    #[Asynchronous(CatalogConfig::PARTY_EVENTS)]
    #[EventHandler(listenTo: self::PERSONAL_DATA_ERASED, endpointId: 'catalog.party.personal_data_erased')]
    public function whenPersonalDataErased(array $payload): void
    {
        $this->personName($payload['id'], (int) $payload['version'], null);
    }

    /** @param array<string, mixed> $payload */
    #[Distributed]
    #[Deduplicated(MessageHeaders::PUBLIC_EVENT_ID, trackingName: 'catalog.party.organization_registered')]
    #[Asynchronous(CatalogConfig::PARTY_EVENTS)]
    #[EventHandler(listenTo: self::ORGANIZATION_REGISTERED, endpointId: 'catalog.party.organization_registered')]
    public function whenOrganizationRegistered(array $payload): void
    {
        $this->organization($payload['id'], (int) $payload['version']);
        foreach ($payload['names'] as $name) {
            $this->organizationName($payload['id'], (int) $payload['version'], $name);
        }
    }

    /** @param array<string, mixed> $payload */
    #[Distributed]
    #[Deduplicated(MessageHeaders::PUBLIC_EVENT_ID, trackingName: 'catalog.party.organization_name_changed')]
    #[Asynchronous(CatalogConfig::PARTY_EVENTS)]
    #[EventHandler(listenTo: self::ORGANIZATION_NAME_CHANGED, endpointId: 'catalog.party.organization_name_changed')]
    public function whenOrganizationNameChanged(array $payload): void
    {
        $this->organization($payload['id'], (int) $payload['version']);
        $this->organizationName($payload['id'], (int) $payload['version'], $payload);
    }

    /**
     * The tables; idempotent. Run by the module's migration.
     *
     * @return list<string>
     */
    public static function schemaSql(): array
    {
        return [
            'CREATE TABLE IF NOT EXISTS ' . self::PARTIES . ' (
                party_id UUID PRIMARY KEY,
                kind TEXT NOT NULL,
                person_name TEXT,
                version INTEGER NOT NULL
            )',
            'CREATE TABLE IF NOT EXISTS ' . self::NAMES . ' (
                party_id UUID NOT NULL,
                use TEXT NOT NULL,
                name TEXT NOT NULL,
                valid_from TIMESTAMPTZ,
                valid_to TIMESTAMPTZ,
                version INTEGER NOT NULL,
                PRIMARY KEY (party_id, use)
            )',
        ];
    }

    private function personName(string $party, int $version, ?string $name): void
    {
        $this->connection()->executeStatement(
            'INSERT INTO ' . self::PARTIES . " AS p (party_id, kind, person_name, version) VALUES (:party, 'person', :name, :version)
             ON CONFLICT (party_id) DO UPDATE SET person_name = EXCLUDED.person_name, version = EXCLUDED.version WHERE p.version < EXCLUDED.version",
            ['party' => $party, 'name' => $name, 'version' => $version],
        );
    }

    private function organization(string $party, int $version): void
    {
        $this->connection()->executeStatement(
            'INSERT INTO ' . self::PARTIES . " AS p (party_id, kind, version) VALUES (:party, 'organization', :version)
             ON CONFLICT (party_id) DO UPDATE SET version = GREATEST(p.version, EXCLUDED.version)",
            ['party' => $party, 'version' => $version],
        );
    }

    /** @param array<string, mixed> $name */
    private function organizationName(string $party, int $version, array $name): void
    {
        $this->connection()->executeStatement(
            'INSERT INTO ' . self::NAMES . ' AS n (party_id, use, name, valid_from, valid_to, version) VALUES (:party, :use, :name, :validFrom, :validTo, :version)
             ON CONFLICT (party_id, use) DO UPDATE SET name = EXCLUDED.name, valid_from = EXCLUDED.valid_from, valid_to = EXCLUDED.valid_to, version = EXCLUDED.version
             WHERE n.version < EXCLUDED.version',
            [
                'party' => $party,
                'use' => $name['use'],
                'name' => $name['name'],
                'validFrom' => self::moment($name['validFrom']),
                'validTo' => self::moment($name['validTo']),
                'version' => $version,
            ],
        );
    }

    /** @param array<string, mixed> $payload */
    private static function fullName(array $payload): ?string
    {
        $name = trim($payload['firstName'] . ' ' . $payload['lastName']);

        return $name === '' ? null : $name;
    }

    private static function moment(?string $moment): ?string
    {
        return $moment === null ? null : StoredValues::date(new \DateTimeImmutable($moment)->setTimezone(new \DateTimeZone('UTC')));
    }

    private function connection(): Connection
    {
        return ReadModelConnection::of($this->connectionFactory);
    }
}
