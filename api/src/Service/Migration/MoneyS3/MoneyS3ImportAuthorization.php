<?php

declare(strict_types=1);

namespace MyInvoice\Service\Migration\MoneyS3;

use MyInvoice\Security\AccessLevel;
use MyInvoice\Security\CrossSupplierAuthorization;
use MyInvoice\Security\RequestAuthorization;
use MyInvoice\Service\Migration\Shared\MigrationBatchActor;
use MyInvoice\Service\Migration\Shared\MigrationCompanyResolver;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Oprávnění ostrého převodu Money S3. Dávka je používá při vložení do fronty i
 * znovu ve workeru nad cílovou firmou, aby členství samo nebylo oprávněním k zápisu.
 */
final class MoneyS3ImportAuthorization
{
    public function __construct(
        private readonly CrossSupplierAuthorization $authorization,
        private readonly MigrationCompanyResolver $companies,
    ) {}

    /** @return list<string> */
    public static function livePermissions(bool $closeHistory): array
    {
        $required = ['utilities.import', 'accounting.journal.write', 'settings.company.write'];
        if ($closeHistory) {
            $required[] = 'accounting.periods.close';
        }
        return $required;
    }

    /** @return list<string> práva navíc k `utilities.import`, které vynucuje route */
    public static function additionalLivePermissions(bool $closeHistory): array
    {
        return array_slice(self::livePermissions($closeHistory), 1);
    }

    /**
     * @return list<int> firmy, ve kterých platí všechna práva ostrého převodu
     */
    public function authorizedSupplierIds(Request $request, bool $closeHistory): array
    {
        return $this->authorization->suppliersAllowing(
            $request,
            self::livePermissions($closeHistory),
            AccessLevel::WRITE,
        );
    }

    /**
     * Před zpracováním položky znovu načte aktivního uživatele, členství a efektivní
     * roli cílové firmy. IČO pochází nejdřív z metadat položky a po rozbalení také
     * přímo ze zálohy; obě podoby proto worker ověřuje touto stejnou cestou.
     */
    public function assertLiveBatchAccess(MigrationBatchActor $actor, string $ico, bool $closeHistory): void
    {
        $existing = $this->companies->findExisting($ico, $actor->allowedSupplierIds);
        if ($existing['access'] === MigrationCompanyResolver::ACCESS_FORBIDDEN) {
            throw self::denied($ico);
        }

        $targetId = $existing['supplier_id'];
        if ($targetId === null) {
            if ($this->authorization->activeUser($actor->userId) === null) {
                throw self::denied($ico);
            }
            return;
        }

        $request = $this->authorization->backgroundRequestFor($actor->userId, $targetId);
        if ($request === null) {
            throw self::denied($ico);
        }
        foreach (self::livePermissions($closeHistory) as $permission) {
            if (!RequestAuthorization::allows($request, $permission, AccessLevel::WRITE)) {
                throw self::denied($ico);
            }
        }
    }

    private static function denied(string $ico): MoneyS3Exception
    {
        return new MoneyS3Exception(
            'company_forbidden',
            "Uživatel, který dávku spustil, už nemá ve firmě s IČO {$ico} oprávnění k ostrému převodu.",
        );
    }
}
