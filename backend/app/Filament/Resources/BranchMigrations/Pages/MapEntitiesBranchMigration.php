<?php

namespace App\Filament\Resources\BranchMigrations\Pages;

use App\Filament\Resources\BranchMigrations\BranchMigrationResource;
use App\Models\BranchMigration;
use App\Models\Category;
use App\Models\Supplier;
use App\Services\BranchMigrationCategoryResolverService;
use App\Services\BranchMigrationSupplierResolverService;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\Concerns\InteractsWithRecord;
use Filament\Resources\Pages\Page;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class MapEntitiesBranchMigration extends Page
{
    use InteractsWithRecord;

    protected static string $resource = BranchMigrationResource::class;

    protected static ?string $title = 'Pemetaan Supplier, Sub-Divisi & Kategori (Produk Baru)';

    protected string $view = 'filament.pages.branch-migration-entity-mapping';

    public string $activeTab = 'suppliers'; // 'suppliers' | 'categories'
    public string $search = '';
    public string $statusFilter = 'all'; // 'all' | 'unmapped' | 'create_new' | 'mapped'
    public int $perPage = 15;
    public int $supplierPage = 1;
    public int $categoryPage = 1;

    /** @var array<string, array{mode: string, target_supplier_id: ?string, clean_new_name: string, division_name: ?string}> */
    public array $supplierDrafts = [];

    /** @var array<string, array{target_category_id: ?string, target_sub_category: ?string}> */
    public array $categoryDrafts = [];

    public ?string $lastSavedMessage = null;

    public function mount(string | int $record): void
    {
        $this->record = $this->resolveRecord($record);

        if (in_array($this->record->status, ['COMPLETED', 'EXECUTING'], true)) {
            $this->redirect(BranchMigrationResource::getUrl('view', ['record' => $this->record]));
            return;
        }

        $this->hydrateDrafts();
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('back_to_session')
                ->label('← Kembali ke Sesi Migrasi')
                ->color('gray')
                ->url(fn () => BranchMigrationResource::getUrl('view', ['record' => $this->record])),

            Action::make('auto_save_all_matched')
                ->label('Simpan Semua yang Sudah Cocok Otomatis')
                ->icon('heroicon-o-bolt')
                ->color('success')
                ->action(function () {
                    $savedSup = $this->commitAllAutoMatchedSuppliers();
                    $savedCat = $this->commitAllAutoMatchedCategories();
                    $this->hydrateDrafts();

                    Notification::make()
                        ->title('Pemetaan Otomatis Tersimpan!')
                        ->body("{$savedSup} grup supplier dan {$savedCat} grup kategori yang cocok ke data master berhasil disimpan ke database.")
                        ->success()
                        ->send();
                }),
        ];
    }

    public function updatedSearch(): void
    {
        $this->supplierPage = 1;
        $this->categoryPage = 1;
    }

    public function updatedStatusFilter(): void
    {
        $this->supplierPage = 1;
        $this->categoryPage = 1;
    }

    public function updatedPerPage(): void
    {
        $this->supplierPage = 1;
        $this->categoryPage = 1;
    }

    public function hydrateDrafts(): void
    {
        /** @var BranchMigration $migration */
        $migration = $this->record->fresh();
        $this->record = $migration;

        $sql = BranchMigration::bucketSqlExpressions();
        $hasSubCol = Schema::hasColumn('branch_migration_items', 'raw_sub_category');
        $hasDivCol = Schema::hasColumn('branch_migration_items', 'mapped_supplier_division_id');
        $hasMappedSubCol = Schema::hasColumn('branch_migration_items', 'mapped_sub_category');

        $supResolver = app(BranchMigrationSupplierResolverService::class);
        $catResolver = app(BranchMigrationCategoryResolverService::class);
        $config = is_array($migration->mapping_config) ? $migration->mapping_config : [];
        $supOverrides = $config['supplier_overrides'] ?? [];
        $catOverrides = $config['category_overrides'] ?? [];
        $subOverrides = $config['subcategory_overrides'] ?? [];

        $supGroups = $migration->items()
            ->whereRaw($sql['new_or_diff'])
            ->whereNotNull('raw_supplier')
            ->where('raw_supplier', '!=', '')
            ->selectRaw('raw_supplier, MAX(mapped_supplier_id) as current_sup_id, COUNT(*) as item_count' . ($hasDivCol ? ', MAX(mapped_supplier_division_id) as current_div_id' : ''))
            ->groupBy('raw_supplier')
            ->orderByDesc('item_count')
            ->get();

        $divNamesById = $hasDivCol
            ? DB::table('supplier_divisions')->pluck('name', 'id')->all()
            : [];

        $newSupDrafts = [];
        foreach ($supGroups as $g) {
            $rawSup = trim((string) $g->raw_supplier);
            if (!$supResolver->isValidRawSupplier($rawSup)) {
                continue;
            }
            $key = $this->encodeKey($rawSup);
            $normKey = $this->normalizeKey($rawSup);
            $resolved = $supResolver->resolve($rawSup, $supOverrides);
            $supId = $g->current_sup_id ?: $resolved['supplier_id'];
            $divName = $resolved['parsed_division'];
            if (!$divName && !empty($g->current_div_id) && isset($divNamesById[$g->current_div_id])) {
                $divName = $divNamesById[$g->current_div_id];
            }

            $isSavedOverride = isset($supOverrides[$normKey]) || !empty($g->current_sup_id);

            $newSupDrafts[$key] = [
                'raw_supplier' => $rawSup,
                'item_count' => (int) $g->item_count,
                'is_consignment' => $supResolver->isConsignmentPrefix($rawSup) || $supResolver->isConsignmentPrefix($resolved['clean_supplier_name'] ?: ''),
                'mode' => $supId ? 'EXISTING' : 'CREATE_CLEAN',
                'target_supplier_id' => $supId ? (string) $supId : '',
                'clean_new_name' => $resolved['clean_supplier_name'] ?: $rawSup,
                'division_name' => (string) ($divName ?? ''),
                'is_saved' => $isSavedOverride && !empty($supId),
            ];
        }
        $this->supplierDrafts = $newSupDrafts;

        $selectCols = 'raw_category, MAX(mapped_category_id) as current_cat_id, COUNT(*) as item_count';
        if ($hasSubCol) $selectCols .= ', raw_sub_category';
        if ($hasMappedSubCol) $selectCols .= ', MAX(mapped_sub_category) as current_sub_cat';

        $catQuery = $migration->items()->whereRaw($sql['new_or_diff']);
        $catGroups = $hasSubCol
            ? $catQuery->selectRaw($selectCols)->groupBy('raw_category', 'raw_sub_category')->orderByDesc('item_count')->get()
            : $catQuery->selectRaw($selectCols)->groupBy('raw_category')->orderByDesc('item_count')->get();

        $newCatDrafts = [];
        foreach ($catGroups as $cg) {
            $rawCat = trim((string) ($cg->raw_category ?? ''));
            $rawSub = $hasSubCol ? trim((string) ($cg->raw_sub_category ?? '')) : '';
            if ($rawCat === '' && $rawSub === '') continue;

            $pairKey = $this->normalizeKey($rawCat) . '||' . $this->normalizeKey($rawSub);
            $encodedKey = $this->encodeKey($pairKey);
            $resCat = $catResolver->resolve($rawCat, $rawSub, $catOverrides, $subOverrides);
            $targetCatId = $cg->current_cat_id ?: $resCat['category_id'];
            $targetSub = ($hasMappedSubCol && !empty($cg->current_sub_cat)) ? $cg->current_sub_cat : $resCat['sub_category'];

            $newCatDrafts[$encodedKey] = [
                'raw_category' => $rawCat,
                'raw_sub_category' => $rawSub,
                'pair_key' => $pairKey,
                'item_count' => (int) $cg->item_count,
                'target_category_id' => $targetCatId ? (string) $targetCatId : '',
                'target_sub_category' => (string) ($targetSub ?? ''),
                'is_saved' => !empty($targetCatId) && (isset($catOverrides[$pairKey]) || !empty($cg->current_cat_id)),
            ];
        }
        $this->categoryDrafts = $newCatDrafts;
    }

    /**
     * Auto-save a single Supplier mapping row immediately to DB (crash/power-outage safe).
     */
    public function saveSingleSupplier(string $encodedKey): void
    {
        if (!isset($this->supplierDrafts[$encodedKey])) {
            return;
        }

        $row = $this->supplierDrafts[$encodedKey];
        $rawSup = $row['raw_supplier'];
        $mode = $row['mode'] ?? 'EXISTING';

        if ($mode === 'EXISTING' && empty($row['target_supplier_id'])) {
            return; // Wait until user selects target supplier
        }
        if ($mode === 'CREATE_CLEAN' && trim((string) ($row['clean_new_name'] ?? '')) === '') {
            return;
        }

        $this->persistSupplierRows([$encodedKey => $row]);
        $this->lastSavedMessage = 'Tersimpan otomatis: ' . $rawSup . ' (' . now()->format('H:i:s') . ')';
    }

    /**
     * Save all visible supplier rows on the current page, and optionally advance to next page.
     */
    public function saveCurrentSupplierPage(bool $nextPage = false): void
    {
        $paginated = $this->getPaginatedSuppliersProperty();
        $toSave = [];
        foreach ($paginated['items'] as $key => $row) {
            if (($row['mode'] ?? 'EXISTING') === 'EXISTING' && empty($row['target_supplier_id'])) {
                continue;
            }
            $toSave[$key] = $row;
        }

        $count = $this->persistSupplierRows($toSave);
        $this->lastSavedMessage = "{$count} baris di halaman {$this->supplierPage} berhasil disimpan (" . now()->format('H:i:s') . ')';

        Notification::make()
            ->title("Halaman {$this->supplierPage} Tersimpan ({$count} Supplier)")
            ->success()
            ->send();

        if ($nextPage && $this->supplierPage < $paginated['total_pages']) {
            $this->supplierPage++;
        }
    }

    public function saveSingleCategory(string $encodedKey): void
    {
        if (!isset($this->categoryDrafts[$encodedKey])) {
            return;
        }
        $row = $this->categoryDrafts[$encodedKey];
        if (empty($row['target_category_id'])) {
            return;
        }

        $this->persistCategoryRows([$encodedKey => $row]);
        $this->lastSavedMessage = 'Kategori tersimpan otomatis: ' . ($row['raw_category'] ?: '-') . ' (' . now()->format('H:i:s') . ')';
    }

    public function saveCurrentCategoryPage(bool $nextPage = false): void
    {
        $paginated = $this->getPaginatedCategoriesProperty();
        $toSave = [];
        foreach ($paginated['items'] as $key => $row) {
            if (!empty($row['target_category_id'])) {
                $toSave[$key] = $row;
            }
        }

        $count = $this->persistCategoryRows($toSave);
        Notification::make()
            ->title("Halaman {$this->categoryPage} Tersimpan ({$count} Kategori)")
            ->success()
            ->send();

        if ($nextPage && $this->categoryPage < $paginated['total_pages']) {
            $this->categoryPage++;
        }
    }

    protected function commitAllAutoMatchedSuppliers(): int
    {
        $toSave = [];
        foreach ($this->supplierDrafts as $key => $row) {
            if (($row['mode'] ?? '') === 'EXISTING' && !empty($row['target_supplier_id'])) {
                $toSave[$key] = $row;
            }
        }
        return $this->persistSupplierRows($toSave);
    }

    protected function commitAllAutoMatchedCategories(): int
    {
        $toSave = [];
        foreach ($this->categoryDrafts as $key => $row) {
            if (!empty($row['target_category_id'])) {
                $toSave[$key] = $row;
            }
        }
        return $this->persistCategoryRows($toSave);
    }

    protected function persistSupplierRows(array $rowsByKey): int
    {
        if (empty($rowsByKey)) {
            return 0;
        }

        /** @var BranchMigration $migration */
        $migration = $this->record;
        $supResolver = app(BranchMigrationSupplierResolverService::class);
        $hasDivCol = Schema::hasColumn('branch_migration_items', 'mapped_supplier_division_id');

        $config = is_array($migration->mapping_config) ? $migration->mapping_config : [];
        $supOverrides = $config['supplier_overrides'] ?? [];
        $saved = 0;

        DB::transaction(function () use ($migration, $rowsByKey, $supResolver, $hasDivCol, &$supOverrides, &$saved) {
            foreach ($rowsByKey as $key => $row) {
                $rawSup = trim((string) ($row['raw_supplier'] ?? ''));
                if ($rawSup === '') continue;

                $supId = ($row['mode'] ?? 'EXISTING') === 'CREATE_CLEAN'
                    ? $supResolver->findOrCreateCleanSupplier($migration->organization_id, (string) $row['clean_new_name'])
                    : ($row['target_supplier_id'] ?? null);

                if (!$supId) continue;

                $supResolver->enforceConsignmentFlagsIfPrefixMatches($supId);

                $divName = trim((string) ($row['division_name'] ?? ''));
                $divId = $divName !== ''
                    ? $supResolver->findOrCreateDivision($supId, $divName, $migration->branch_id)
                    : null;

                $normKey = $this->normalizeKey($rawSup);
                $supOverrides[$normKey] = [
                    'supplier_id' => $supId,
                    'division_id' => $divId,
                    'division_name' => $divName ?: null,
                ];

                $payload = ['mapped_supplier_id' => $supId];
                if ($hasDivCol) {
                    $payload['mapped_supplier_division_id'] = $divId;
                }
                $migration->items()->where('raw_supplier', $rawSup)->update($payload);

                // Update live draft in memory so UI reflects saved state immediately
                $this->supplierDrafts[$key]['mode'] = 'EXISTING';
                $this->supplierDrafts[$key]['target_supplier_id'] = $supId;
                $this->supplierDrafts[$key]['is_saved'] = true;
                $saved++;
            }

            $config = is_array($migration->mapping_config) ? $migration->mapping_config : [];
            $config['supplier_overrides'] = $supOverrides;
            $migration->updateQuietly(['mapping_config' => $config]);
        });

        return $saved;
    }

    protected function persistCategoryRows(array $rowsByKey): int
    {
        if (empty($rowsByKey)) {
            return 0;
        }

        /** @var BranchMigration $migration */
        $migration = $this->record;
        $hasSubCol = Schema::hasColumn('branch_migration_items', 'raw_sub_category');
        $hasMappedSubCol = Schema::hasColumn('branch_migration_items', 'mapped_sub_category');

        $config = is_array($migration->mapping_config) ? $migration->mapping_config : [];
        $catOverrides = $config['category_overrides'] ?? [];
        $subOverrides = $config['subcategory_overrides'] ?? [];
        $saved = 0;

        DB::transaction(function () use ($migration, $rowsByKey, $hasSubCol, $hasMappedSubCol, &$catOverrides, &$subOverrides, &$saved) {
            foreach ($rowsByKey as $key => $crow) {
                $rawCat = trim((string) ($crow['raw_category'] ?? ''));
                $rawSub = trim((string) ($crow['raw_sub_category'] ?? ''));
                $catId = $crow['target_category_id'] ?? null;
                if (!$catId) continue;

                $subVal = !empty($crow['target_sub_category']) ? strtoupper(trim((string) $crow['target_sub_category'])) : null;
                $pairKey = $this->normalizeKey($rawCat) . '||' . $this->normalizeKey($rawSub);

                $catOverrides[$pairKey] = $catId;
                if ($subVal) {
                    $subOverrides[$pairKey] = $subVal;
                }

                $q = $migration->items()->where('raw_category', $rawCat);
                if ($hasSubCol) {
                    $rawSub === ''
                        ? $q->where(fn ($sq) => $sq->whereNull('raw_sub_category')->orWhere('raw_sub_category', ''))
                        : $q->where('raw_sub_category', $rawSub);
                }

                $payload = ['mapped_category_id' => $catId];
                if ($hasMappedSubCol) {
                    $payload['mapped_sub_category'] = $subVal;
                }
                $q->update($payload);

                $this->categoryDrafts[$key]['is_saved'] = true;
                $saved++;
            }

            $config = is_array($migration->mapping_config) ? $migration->mapping_config : [];
            $config['category_overrides'] = $catOverrides;
            $config['subcategory_overrides'] = $subOverrides;
            $migration->updateQuietly(['mapping_config' => $config]);
        });

        return $saved;
    }

    public function getSupplierOptionsProperty(): array
    {
        return Supplier::orderBy('name')->pluck('name', 'id')->toArray();
    }

    public function getCategoryOptionsProperty(): array
    {
        return Category::orderBy('name')->pluck('name', 'id')->toArray();
    }

    public function getSubCategoryOptionsProperty(): array
    {
        return app(BranchMigrationCategoryResolverService::class)->getStandardSubCategoryOptions();
    }

    public function getSummaryStatsProperty(): array
    {
        $totalSup = count($this->supplierDrafts);
        $savedSup = count(array_filter($this->supplierDrafts, fn ($r) => !empty($r['is_saved'])));
        $createNewSup = count(array_filter($this->supplierDrafts, fn ($r) => ($r['mode'] ?? '') === 'CREATE_CLEAN'));

        $totalCat = count($this->categoryDrafts);
        $savedCat = count(array_filter($this->categoryDrafts, fn ($r) => !empty($r['is_saved'])));

        return [
            'total_suppliers' => $totalSup,
            'saved_suppliers' => $savedSup,
            'unsaved_suppliers' => max(0, $totalSup - $savedSup),
            'create_new_suppliers' => $createNewSup,
            'total_categories' => $totalCat,
            'saved_categories' => $savedCat,
            'unsaved_categories' => max(0, $totalCat - $savedCat),
        ];
    }

    public function getPaginatedSuppliersProperty(): array
    {
        $needle = mb_strtoupper(trim($this->search));
        $supNames = $this->supplierOptions;

        $filtered = array_filter($this->supplierDrafts, function (array $r) use ($needle, $supNames) {
            if ($this->statusFilter === 'unmapped' && !empty($r['is_saved'])) {
                return false;
            }
            if ($this->statusFilter === 'create_new' && ($r['mode'] ?? '') !== 'CREATE_CLEAN') {
                return false;
            }
            if ($this->statusFilter === 'mapped' && empty($r['is_saved'])) {
                return false;
            }

            if ($needle !== '') {
                $targetName = !empty($r['target_supplier_id']) ? ($supNames[$r['target_supplier_id']] ?? '') : '';
                $haystack = mb_strtoupper($r['raw_supplier'] . ' ' . $targetName . ' ' . ($r['clean_new_name'] ?? '') . ' ' . ($r['division_name'] ?? ''));
                if (!str_contains($haystack, $needle)) {
                    return false;
                }
            }
            return true;
        });

        $total = count($filtered);
        $totalPages = max(1, (int) ceil($total / max(1, $this->perPage)));
        $page = max(1, min($this->supplierPage, $totalPages));
        $offset = ($page - 1) * $this->perPage;

        return [
            'items' => array_slice($filtered, $offset, $this->perPage, true),
            'total' => $total,
            'page' => $page,
            'total_pages' => $totalPages,
            'from' => $total > 0 ? $offset + 1 : 0,
            'to' => min($total, $offset + $this->perPage),
        ];
    }

    public function getPaginatedCategoriesProperty(): array
    {
        $needle = mb_strtoupper(trim($this->search));
        $catNames = $this->categoryOptions;

        $filtered = array_filter($this->categoryDrafts, function (array $r) use ($needle, $catNames) {
            if ($this->statusFilter === 'unmapped' && !empty($r['is_saved'])) {
                return false;
            }
            if ($this->statusFilter === 'mapped' && empty($r['is_saved'])) {
                return false;
            }

            if ($needle !== '') {
                $targetName = !empty($r['target_category_id']) ? ($catNames[$r['target_category_id']] ?? '') : '';
                $haystack = mb_strtoupper(($r['raw_category'] ?? '') . ' ' . ($r['raw_sub_category'] ?? '') . ' ' . $targetName . ' ' . ($r['target_sub_category'] ?? ''));
                if (!str_contains($haystack, $needle)) {
                    return false;
                }
            }
            return true;
        });

        $total = count($filtered);
        $totalPages = max(1, (int) ceil($total / max(1, $this->perPage)));
        $page = max(1, min($this->categoryPage, $totalPages));
        $offset = ($page - 1) * $this->perPage;

        return [
            'items' => array_slice($filtered, $offset, $this->perPage, true),
            'total' => $total,
            'page' => $page,
            'total_pages' => $totalPages,
            'from' => $total > 0 ? $offset + 1 : 0,
            'to' => min($total, $offset + $this->perPage),
        ];
    }

    public function setSupplierPage(int $page): void
    {
        $this->supplierPage = max(1, $page);
    }

    public function setCategoryPage(int $page): void
    {
        $this->categoryPage = max(1, $page);
    }

    protected function encodeKey(string $raw): string
    {
        return 'k_' . md5($raw);
    }

    protected function normalizeKey(string $raw): string
    {
        return trim(preg_replace('/\s+/', ' ', strtoupper($raw)));
    }
}
