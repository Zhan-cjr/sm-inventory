<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

class BranchMigrationCategoryResolverService
{
    protected bool $indexed = false;
    protected array $categoriesByClean = [];
    protected array $subCategoriesByCat = [];
    protected array $allSubCategories = [];

    public function ensureIndexed(): void
    {
        if ($this->indexed) return;

        foreach (DB::table('categories')->select(['id', 'name', 'code'])->get() as $c) {
            $this->categoriesByClean[$this->alphaNum((string) $c->name)] = $c->id;
            if (!empty($c->code)) {
                $this->categoriesByClean[$this->alphaNum((string) $c->code)] = $c->id;
            }
        }

        $subRows = DB::table('products')
            ->whereNotNull('sub_category')
            ->where('sub_category', '!=', '')
            ->select(['category_id', 'sub_category'])
            ->distinct()
            ->get();

        foreach ($subRows as $sr) {
            $sub = trim((string) $sr->sub_category);
            $norm = $this->alphaNum($sub);
            if ($norm === '') continue;
            $this->allSubCategories[$norm] ??= $sub;
            if ($sr->category_id) {
                $this->subCategoriesByCat[$sr->category_id][$norm] ??= $sub;
            }
        }

        $this->indexed = true;
    }

    public function resolve(?string $rawCat, ?string $rawSubCat = null, array $catOverrides = [], array $subOverrides = []): array
    {
        $this->ensureIndexed();
        $catKey = $this->collapseSpaces(strtoupper(trim((string) $rawCat)));
        $subKey = $this->collapseSpaces(strtoupper(trim((string) $rawSubCat)));
        $pairKey = "{$catKey}||{$subKey}";

        $categoryId = $catOverrides[$pairKey] ?? $catOverrides[$catKey] ?? $this->matchStandardCategory($catKey, $subKey);
        $subCategory = null;
        if (array_key_exists($pairKey, $subOverrides) && $subOverrides[$pairKey] !== null && $subOverrides[$pairKey] !== '') {
            $subCategory = $subOverrides[$pairKey];
        } elseif ($subKey !== '') {
            $subCategory = $subOverrides[$subKey] ?? $this->matchStandardSubCategory($subKey, $categoryId);
        }

        return [
            'category_id' => $categoryId,
            'sub_category' => $subCategory,
        ];
    }

    public function getStandardSubCategoryOptions(?string $categoryId = null): array
    {
        $this->ensureIndexed();
        $source = ($categoryId && !empty($this->subCategoriesByCat[$categoryId]))
            ? $this->subCategoriesByCat[$categoryId]
            : $this->allSubCategories;

        $opts = [];
        foreach ($source as $label) {
            $opts[$label] = $label;
        }
        ksort($opts);
        return $opts;
    }

    protected function matchStandardCategory(string $catKey, string $subKey): ?string
    {
        if ($catKey === 'FOOD' && preg_match('/(DRINK|MINERAL|SYRUP|SIRUP|MINUMAN)/', $subKey)) {
            if (isset($this->categoriesByClean['DRINK'])) return $this->categoriesByClean['DRINK'];
        }

        $clean = $this->alphaNum($catKey);
        if ($clean !== '' && isset($this->categoriesByClean[$clean])) {
            return $this->categoriesByClean[$clean];
        }

        $synonyms = [
            'NONFOOD' => ['NONFOOD'],
            'BABYPRODUCT' => ['BABYKIDS', 'BABY'],
            'BABYPRODUK' => ['BABYKIDS', 'BABY'],
            'BABY' => ['BABYKIDS', 'BABY'],
            'KOSMETIK' => ['KOSMETIKPERAWATANDIRI', 'KOSMETIK'],
            'OBATOBATAN' => ['OBATKESEHATAN', 'OBAT'],
            'OBAT' => ['OBATKESEHATAN', 'OBAT'],
            'PERISHABLE' => ['PERISHABLEFRESH', 'PERISHABLE'],
            'PRT' => ['HOUSEHOLDELEKTRONIK', 'HOUSEHOLD'],
            'RUMAHTANGGA' => ['HOUSEHOLDELEKTRONIK'],
            'ELEKTRONIK' => ['HOUSEHOLDELEKTRONIK'],
            'ATK' => ['ATK', 'ATKPERLENGKAPANKANTOR'],
        ];

        foreach ($synonyms[$clean] ?? [] as $targetClean) {
            if (isset($this->categoriesByClean[$targetClean])) return $this->categoriesByClean[$targetClean];
        }

        foreach ($this->categoriesByClean as $dbClean => $id) {
            if ($clean !== '' && strlen($clean) >= 4 && str_starts_with($dbClean, $clean)) return $id;
        }
        return null;
    }

    protected function matchStandardSubCategory(string $subKey, ?string $categoryId): string
    {
        $norm = $this->alphaNum($subKey);
        if ($categoryId && isset($this->subCategoriesByCat[$categoryId][$norm])) {
            return $this->subCategoriesByCat[$categoryId][$norm];
        }
        if (isset($this->allSubCategories[$norm])) {
            return $this->allSubCategories[$norm];
        }

        $keywordMap = [
            'BISKUIT' => 'BISKUIT, WAFER & KUE',
            'SHAMPO' => 'SAMPO & KONDISIONER',
            'SAMPO' => 'SAMPO & KONDISIONER',
            'HAND SOAP' => 'SABUN MANDI',
            'SABUN MANDI' => 'SABUN MANDI',
            'PARFUM' => 'PARFUM & DEODORAN',
            'SUSU BUBUK' => 'SUSU BUBUK & KENTAL MANIS',
            'ENERGY DRINK' => 'MINUMAN SIAP MINUM (BTL/KLG/KOTAK)',
            'SOFT DRINK' => 'MINUMAN SIAP MINUM (BTL/KLG/KOTAK)',
            'DIAPER' => 'POPOK DEWASA / DIAPERS',
            'PASTA GIGI' => 'PERAWATAN GIGI & MULUT (ORAL CARE)',
            'PERMEN' => 'PERMEN & COKELAT',
            'BABY PRODUK' => 'PERAWATAN & MANDI BAYI (BABYCARE)',
            'PERAWATN BAYI' => 'PERAWATAN & MANDI BAYI (BABYCARE)',
            'TEH/KOPI' => 'KOPI, TEH & SEREAL',
            'CREAM WAJAH' => 'PERAWATAN WAJAH (SKIN CARE)',
            'PENY WAJAH' => 'PERAWATAN WAJAH (SKIN CARE)',
            'KOSMETIK' => 'KOSMETIK & MAKE UP',
            'GLASS CLEANER' => 'PEMBERSIH LANTAI & SANITASI',
            'DISENPECTANT' => 'PEMBERSIH LANTAI & SANITASI',
            'PEWANGI RUANG' => 'PEMBERSIH KACA & PERABOT',
            'BAHAN KUE' => 'BUMBU MASAK & SANTAN',
            'SEREAL' => 'KOPI, TEH & SEREAL',
            'OBAT' => 'OBAT BEBAS & TERBATAS (OTC)',
        ];

        foreach ($keywordMap as $needle => $standardLabel) {
            if (str_contains($subKey, $needle)) {
                $stdNorm = $this->alphaNum($standardLabel);
                return $this->allSubCategories[$stdNorm] ?? $standardLabel;
            }
        }

        $pool = ($categoryId && !empty($this->subCategoriesByCat[$categoryId]))
            ? $this->subCategoriesByCat[$categoryId]
            : $this->allSubCategories;

        $bestLabel = null;
        $bestSim = 0.0;
        foreach ($pool as $candNorm => $candLabel) {
            similar_text($norm, $candNorm, $sim);
            if ($sim >= 78.0 && $sim > $bestSim) {
                $bestSim = $sim;
                $bestLabel = $candLabel;
            }
        }

        return $bestLabel ?? $subKey;
    }

    protected function alphaNum(string $s): string
    {
        return preg_replace('/[^A-Z0-9]/', '', strtoupper($s));
    }

    protected function collapseSpaces(string $s): string
    {
        return trim(preg_replace('/\s+/', ' ', $s));
    }
}
