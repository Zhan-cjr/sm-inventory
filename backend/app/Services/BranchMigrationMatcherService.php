<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

class BranchMigrationMatcherService
{
    protected bool $indexed = false;
    protected array $byBarcode = [];
    protected array $byBarcodePrefix9 = [];
    protected array $byExactName = [];
    protected array $byCleanName = [];
    protected array $byTokenKey = [];
    protected array $byBrandWord = [];
    protected array $bySupplierId = [];

    public function __construct(
        protected BranchMigrationSupplierResolverService $supplierResolver,
        protected BranchMigrationCategoryResolverService $categoryResolver,
        protected BranchMigrationCommodityMatcherService $commodityMatcher,
        protected BranchMigrationBrandNormalizer $brandNormalizer
    ) {}

    public function ensureCatalogIndexed(): void
    {
        if ($this->indexed) return;

        $this->supplierResolver->ensureIndexed();
        $this->categoryResolver->ensureIndexed();
        $this->commodityMatcher->reset();

        $products = DB::table('products')
            ->select([
                'id', 'sku', 'barcode', 'name', 'cost_price', 'selling_price',
                'category_id', 'sub_category', 'supplier_id', 'supplier_division_id', 'metadata',
            ])
            ->get();

        $productById = [];
        foreach ($products as $p) {
            $exact = $this->normalizeExactName((string) $p->name);
            $clean = $this->normalizeCleanName((string) $p->name);
            $tokenKey = $this->buildTokenSignature($clean);
            $words = array_values(array_filter(explode(' ', $clean), fn ($w) => strlen($w) > 1));

            // Cache normalized attributes on stdClass for ultra-fast full-bucket comparison
            $p->_clean = $clean;
            $p->_token_sorted = $tokenKey;
            $p->_words = $words;
            $p->_bare_words = array_map(fn ($w) => $this->stripUnitSuffix($w), $words);
            $p->_sizes = $this->brandNormalizer->extractComparableSizes($clean);
            $p->_qual_sizes = $this->brandNormalizer->extractQualitativeSizes($clean);
            $p->_flavors = $this->brandNormalizer->extractFlavors($clean);
            $p->_strict_counts = $this->brandNormalizer->extractStrictCounts($clean);
            $p->_colors = $this->brandNormalizer->extractColors($clean);
            $p->_small_nums = $this->brandNormalizer->extractSmallNumbers($clean);

            $productById[$p->id] = $p;
            $this->commodityMatcher->indexGlobalProduct($p);

            $bc = trim((string) ($p->barcode ?? ''));
            if ($bc !== '' && $bc !== '-') {
                $this->registerBarcodeIndex($bc, $p);
            }

            if (!empty($p->metadata)) {
                $meta = is_string($p->metadata) ? json_decode($p->metadata, true) : (array) $p->metadata;
                if (!empty($meta['additional_barcodes'])) {
                    $addCodes = is_array($meta['additional_barcodes'])
                        ? $meta['additional_barcodes']
                        : explode(',', (string) $meta['additional_barcodes']);
                    foreach ($addCodes as $code) {
                        $this->registerBarcodeIndex(trim((string) $code), $p);
                    }
                }
            }

            if ($exact !== '') $this->byExactName[$exact][] = $p;
            if ($clean !== '') {
                $this->byCleanName[$clean][] = $p;
                $brand = $this->extractBrandWord($clean);
                if (strlen($brand) >= 2) {
                    $this->byBrandWord[$brand][] = $p;
                }
            }
            if ($tokenKey !== '') $this->byTokenKey[$tokenKey][] = $p;
            if (!empty($p->supplier_id)) {
                $this->bySupplierId[$p->supplier_id][] = $p;
            }
        }

        if (DB::getSchemaBuilder()->hasTable('product_barcodes')) {
            foreach (DB::table('product_barcodes')->select(['product_id', 'barcode'])->get() as $pb) {
                if (isset($productById[$pb->product_id])) {
                    $this->registerBarcodeIndex(trim((string) $pb->barcode), $productById[$pb->product_id]);
                }
            }
        }

        $this->indexed = true;
    }

    protected function registerBarcodeIndex(string $bc, object $product): void
    {
        if ($bc === '') return;
        $this->byBarcode[$bc] ??= $product;
        $noDot = rtrim($bc, '.');
        if ($noDot !== '') $this->byBarcode[$noDot] ??= $product;
        if (ctype_digit($bc)) {
            if (str_starts_with($bc, '0')) {
                $noZero = ltrim($bc, '0');
                if ($noZero !== '') $this->byBarcode[$noZero] ??= $product;
            }
            if (strlen($bc) >= 12) {
                $pref9 = substr($bc, 0, 9);
                $this->byBarcodePrefix9[$pref9][$product->id] = $product;
            }
        }
    }

    public function matchRow(
        ?string $rawBarcode,
        string $rawName,
        float $rawCost,
        float $rawPrice,
        ?string $rawSupplier = null,
        ?string $rawCategory = null,
        ?string $rawSubCategory = null,
        array $config = [],
        ?string $rawSku = null
    ): array {
        $this->ensureCatalogIndexed();
        $cleanBarcode = trim((string) $rawBarcode);
        $cleanName = $this->normalizeCleanName($rawName);

        $supRes = $this->supplierResolver->resolve($rawSupplier, $config['supplier_overrides'] ?? []);
        $catRes = $this->categoryResolver->resolve(
            $rawCategory,
            $rawSubCategory,
            $config['category_overrides'] ?? [],
            $config['subcategory_overrides'] ?? []
        );

        // 0. Canonical Generic Commodity Match (Aqua/Amidis/Cleo Galon, Gas Elpiji/LPG, Materai, Telur Ayam Negeri)
        $commodityProd = $this->commodityMatcher->matchCommodity($rawName, $rawPrice);
        if ($commodityProd) {
            return $this->buildGlobalMatchedPayload(
                $commodityProd,
                'EXACT_NAME',
                100.0,
                'MERGE_AS_ALIAS',
                "Komoditas Standar otomatis ditautkan ke '{$commodityProd->name}' [SKU: {$commodityProd->sku}] (Harga Global: Rp " . number_format((float) $commodityProd->selling_price, 0, ',', '.') . ").",
                $supRes,
                $catRes
            );
        }

        // 1. Exact Barcode / Multi-Barcode Match
        if ($cleanBarcode !== '') {
            $bcMatch = $this->byBarcode[$cleanBarcode]
                ?? $this->byBarcode[rtrim($cleanBarcode, '.')]
                ?? (ctype_digit($cleanBarcode) ? ($this->byBarcode[ltrim($cleanBarcode, '0')] ?? null) : null);

            if ($bcMatch) {
                $prodClean = $bcMatch->_clean ?? $this->normalizeCleanName((string) $bcMatch->name);
                similar_text($cleanName, $prodClean, $nameSim);
                $sameFirstBrand = $this->extractBrandWord($cleanName) === $this->extractBrandWord($prodClean);

                if ($nameSim < 35.0 && !$sameFirstBrand) {
                    return [
                        'matched_product_id' => $bcMatch->id,
                        'mapped_supplier_id' => $supRes['supplier_id'],
                        'mapped_supplier_division_id' => $supRes['division_id'],
                        'mapped_category_id' => $catRes['category_id'],
                        'mapped_sub_category' => $catRes['sub_category'],
                        'match_type' => 'COLLISION',
                        'match_score' => round($nameSim, 1),
                        'suggested_action' => 'CREATE_NEW',
                        'notes' => "⚠️ Konflik Barcode: '{$cleanBarcode}' dipakai oleh '{$bcMatch->name}' (Rp " . number_format((float) $bcMatch->selling_price, 0, ',', '.') . ").",
                    ];
                }

                return $this->buildGlobalMatchedPayload(
                    $bcMatch,
                    'EXACT_BARCODE',
                    100.0,
                    'UPDATE_STOCK',
                    "Cocok Barcode dengan '{$bcMatch->name}' (Harga Global: Rp " . number_format((float) $bcMatch->selling_price, 0, ',', '.') . ").",
                    $supRes,
                    $catRes
                );
            }
        }

        // 1.5 Fallback: Excel SKU / Kode Barang holds a real barcode when UPC/Barcode did not match
        $skuFallback = $this->matchBySkuBarcodeFallback($rawSku, $cleanBarcode, $cleanName, $rawPrice, $supRes, $catRes);
        if ($skuFallback !== null) {
            return $skuFallback;
        }

        // 2. Direct Normalized Name / Order-Independent Token Signature Match
        $exactKey = $this->normalizeExactName($rawName);
        $tokenKey = $this->buildTokenSignature($cleanName);
        $directCandidates = $this->byExactName[$exactKey]
            ?? $this->byCleanName[$cleanName]
            ?? ($tokenKey !== '' ? ($this->byTokenKey[$tokenKey] ?? []) : []);

        if (!empty($directCandidates)) {
            $best = $this->pickClosestPriceCandidate($directCandidates, $rawCost, $rawPrice);
            $p = $best['product'];
            $priceDiff = $best['price_diff_ratio'];
            $prices = $this->resolveComparablePrices($p, $rawCost, $rawPrice);
            $isUomWarning = $priceDiff > 2.5 && $prices['branch'] > 0 && $prices['global'] > 0;

            return $this->buildGlobalMatchedPayload(
                $p,
                'SIMILARITY',
                $isUomWarning ? 78.0 : round(max(89.0, 99.0 - ($priceDiff * 20)), 1),
                $isUomWarning ? 'CREATE_NEW' : 'MERGE_AS_ALIAS',
                $this->formatSimilarityNote($p, $rawCost, $rawPrice, $priceDiff, $isUomWarning),
                $supRes,
                $catRes
            );
        }

        // 3. Full Brand Bucket + Truncated EAN Prefix Candidate Pool (no 120-item cutoff!)
        $brandWord = $this->extractBrandWord($cleanName);
        $candidateMap = [];

        if ($brandWord !== '' && isset($this->byBrandWord[$brandWord])) {
            foreach ($this->byBrandWord[$brandWord] as $cand) {
                $candidateMap[$cand->id] = $cand;
            }
        }

        $isTruncatedEanPrefix = ctype_digit($cleanBarcode) && strlen($cleanBarcode) >= 9 && strlen($cleanBarcode) <= 11;
        if ($isTruncatedEanPrefix) {
            $pref9 = substr($cleanBarcode, 0, 9);
            foreach ($this->byBarcodePrefix9[$pref9] ?? [] as $cand) {
                $candidateMap[$cand->id] = $cand;
            }
        }

        $isKonsinyasi = stripos((string) $rawCategory, 'KONSINYASI') !== false;
        $resolvedSupplierId = $supRes['supplier_id'] ?? null;
        if ($resolvedSupplierId && isset($this->bySupplierId[$resolvedSupplierId]) && ($isKonsinyasi || empty($candidateMap))) {
            foreach ($this->bySupplierId[$resolvedSupplierId] as $cand) {
                $candidateMap[$cand->id] = $cand;
            }
        }

        if (!empty($candidateMap)) {
            $fuzzy = $this->findBestCandidate($cleanName, $tokenKey, $cleanBarcode, $isTruncatedEanPrefix, $rawCost, $rawPrice, $candidateMap, $resolvedSupplierId);
            if ($fuzzy && $fuzzy['score'] >= 74.0) {
                $p = $fuzzy['product'];
                $prices = $this->resolveComparablePrices($p, $rawCost, $rawPrice);
                $isUomWarning = $fuzzy['price_diff_ratio'] > 2.5 && $prices['branch'] > 0 && $prices['global'] > 0;
                return $this->buildGlobalMatchedPayload(
                    $p,
                    'SIMILARITY',
                    $fuzzy['score'],
                    $isUomWarning ? 'CREATE_NEW' : 'MERGE_AS_ALIAS',
                    $this->formatSimilarityNote($p, $rawCost, $rawPrice, $fuzzy['price_diff_ratio'], $isUomWarning),
                    $supRes,
                    $catRes
                );
            }
        }

        return [
            'matched_product_id' => null,
            'mapped_supplier_id' => $supRes['supplier_id'],
            'mapped_supplier_division_id' => $supRes['division_id'],
            'mapped_category_id' => $catRes['category_id'],
            'mapped_sub_category' => $catRes['sub_category'],
            'match_type' => 'NEW_PRODUCT',
            'match_score' => 0.0,
            'suggested_action' => 'CREATE_NEW',
            'notes' => 'Produk baru (tidak ditemukan kemiripan di master global).',
        ];
    }

    protected function matchBySkuBarcodeFallback(
        ?string $rawSku,
        string $cleanBarcode,
        string $cleanName,
        float $rawPrice,
        array $supRes,
        array $catRes
    ): ?array {
        $cleanSku = trim((string) $rawSku);
        $skuDigits = rtrim($cleanSku, '.');
        if ($skuDigits === '' || $skuDigits === $cleanBarcode || !ctype_digit($skuDigits)) {
            return null;
        }
        $len = strlen($skuDigits);
        if ($len < 8 || $len > 14) {
            return null;
        }

        $skuMatch = $this->byBarcode[$skuDigits]
            ?? $this->byBarcode[ltrim($skuDigits, '0')]
            ?? null;
        if (!$skuMatch) {
            return null;
        }

        $prodClean = $skuMatch->_clean ?? $this->normalizeCleanName((string) $skuMatch->name);
        similar_text($cleanName, $prodClean, $nameSim);
        $sameFirstBrand = $this->extractBrandWord($cleanName) !== ''
            && $this->extractBrandWord($cleanName) === $this->extractBrandWord($prodClean);

        $inputWords = array_values(array_filter(explode(' ', $cleanName), fn ($w) => strlen($w) > 1));
        $inputBareWords = array_map(fn ($w) => $this->stripUnitSuffix($w), $inputWords);
        $commonBareCount = count(array_intersect($inputBareWords, $skuMatch->_bare_words ?? []));

        if ($nameSim < 50.0 && !$sameFirstBrand && $commonBareCount < 2) {
            return null;
        }

        $gSell = (float) $skuMatch->selling_price;
        $isUomWarning = ($rawPrice > 0 && $gSell > 0) && (max($rawPrice, $gSell) / min($rawPrice, $gSell) > 2.5);
        $score = $isUomWarning ? 78.0 : round(max(85.0, min(98.0, $nameSim + 15.0)), 1);
        $action = $isUomWarning ? 'CREATE_NEW' : 'MERGE_AS_ALIAS';
        $note = "⚠️ Barcode Excel '{$cleanBarcode}' tidak ditemukan di global, namun Kode Barang/SKU '{$skuDigits}' cocok dengan '{$skuMatch->name}' [SKU: {$skuMatch->sku}] (Harga Global: Rp " . number_format($gSell, 0, ',', '.') . ")." . ($isUomWarning ? " Periksa satuan/harga!" : "");

        return $this->buildGlobalMatchedPayload(
            $skuMatch,
            'SIMILARITY',
            $score,
            $action,
            $note,
            $supRes,
            $catRes
        );
    }

    protected function buildGlobalMatchedPayload(object $p, string $type, float $score, string $action, string $notes, array $supRes, array $catRes): array
    {
        return [
            'matched_product_id' => $p->id,
            'mapped_supplier_id' => $p->supplier_id ?? $supRes['supplier_id'],
            'mapped_supplier_division_id' => $p->supplier_division_id ?? $supRes['division_id'],
            'mapped_category_id' => $p->category_id ?? $catRes['category_id'],
            'mapped_sub_category' => $p->sub_category ?? $catRes['sub_category'],
            'match_type' => $type,
            'match_score' => $score,
            'suggested_action' => $action,
            'notes' => $notes,
        ];
    }

    protected function findBestCandidate(
        string $cleanInput,
        string $inputTokenSorted,
        string $cleanBarcode,
        bool $isTruncatedEanPrefix,
        float $rawCost,
        float $rawPrice,
        array $candidates,
        ?string $resolvedSupplierId = null
    ): ?array {
        $inputWords = array_values(array_filter(explode(' ', $cleanInput), fn ($w) => strlen($w) > 1));
        $inputBareWords = array_map(fn ($w) => $this->stripUnitSuffix($w), $inputWords);
        $inputWordCount = max(1, count($inputWords));
        $inputSizes = $this->brandNormalizer->extractComparableSizes($cleanInput);
        $inputQualSizes = $this->brandNormalizer->extractQualitativeSizes($cleanInput);
        $inputFlavors = $this->brandNormalizer->extractFlavors($cleanInput);
        $inputStrictCounts = $this->brandNormalizer->extractStrictCounts($cleanInput);
        $inputColors = $this->brandNormalizer->extractColors($cleanInput);
        $inputSmallNums = $this->brandNormalizer->extractSmallNumbers($cleanInput);

        $best = null;
        $highestCombined = 0.0;

        foreach ($candidates as $p) {
            $prodWords = $p->_words;
            $prodBareWords = $p->_bare_words;
            $prodWordCount = max(1, count($prodWords));

            // Compare unit-stripped tokens too so "160ML" matches "160" on global products
            $commonBareCount = count(array_intersect($inputBareWords, $prodBareWords));
            $diceOverlap = (2.0 * $commonBareCount) / ($inputWordCount + $prodWordCount);

            $barcodePrefixMatch = $isTruncatedEanPrefix
                && !empty($p->barcode)
                && str_starts_with((string) $p->barcode, $cleanBarcode);

            if ($commonBareCount < 2 && $diceOverlap < 0.45 && !$barcodePrefixMatch) {
                continue;
            }

            // Hard block conflicting or asymmetric flavors (e.g. ARBEIN vs NANAS, COKLAT vs COKLAT KACANG)
            $prodFlavors = $p->_flavors ?? [];
            if (!empty($inputFlavors) && !empty($prodFlavors)) {
                $inF = $inputFlavors;
                $prF = $prodFlavors;
                sort($inF);
                sort($prF);
                if ($inF !== $prF) {
                    continue;
                }
            }

            // Hard block conflicting strict counts like 4OZ vs 2OZ or ISI 3 vs ISI 2
            $prodStrictCounts = $p->_strict_counts ?? [];
            if (!empty($inputStrictCounts) && !empty($prodStrictCounts)) {
                foreach ($inputStrictCounts as $ic) {
                    [$prefix] = explode(':', $ic, 2);
                    foreach ($prodStrictCounts as $pc) {
                        if (str_starts_with($pc, $prefix . ':') && $pc !== $ic) {
                            continue 3;
                        }
                    }
                }
            }

            // Hard block conflicting qualitative sizes (e.g. KECIL vs BESAR, S vs M, PJG vs PDK)
            $prodQualSizes = $p->_qual_sizes ?? [];
            $hasInputQual = !empty($inputQualSizes);
            $hasProdQual = !empty($prodQualSizes);
            if ($hasInputQual && $hasProdQual && empty(array_intersect($inputQualSizes, $prodQualSizes))) {
                continue;
            }

            // Hard block conflicting small standalone numbers (e.g. "CORONG PLS 9" vs "CORONG PLS 12")
            $prodSmallNums = $p->_small_nums ?? [];
            if (!empty($inputSmallNums) && !empty($prodSmallNums) && empty(array_intersect($inputSmallNums, $prodSmallNums))) {
                continue;
            }

            // Hard block conflicting colors (e.g. HITAM vs PUTIH)
            $prodColors = $p->_colors ?? [];
            $hasInputColor = !empty($inputColors);
            $hasProdColor = !empty($prodColors);
            if ($hasInputColor && $hasProdColor && empty(array_intersect($inputColors, $prodColors))) {
                continue;
            }

            $prices = $this->resolveComparablePrices($p, $rawCost, $rawPrice);
            $branchCmpPrice = $prices['branch'];
            $globalCmpPrice = $prices['global'];
            $priceDiffRatio = ($branchCmpPrice > 0 && $globalCmpPrice > 0)
                ? abs($branchCmpPrice - $globalCmpPrice) / max($branchCmpPrice, $globalCmpPrice)
                : 0.25;

            // Size compatibility check: reward matching gram/ml sizes, allow shrinkflation, penalize conflicting sizes
            $sizeAdjustment = 0.0;
            $prodSizes = $p->_sizes;
            if (!empty($inputSizes) && !empty($prodSizes)) {
                if ($this->sizesAreCompatible($inputSizes, $prodSizes, $priceDiffRatio)) {
                    $sizeAdjustment = 6.0;
                } else {
                    $sizeAdjustment = -20.0;
                }
            }

            // One-sided qualitative size or color (e.g. "SPON MANDI BESAR" vs "SPON MANDI", "HANGER KAWAT WRN" vs "HANGER KAWAT"):
            // only allow when comparable price is identical
            $isSamePrice = $branchCmpPrice > 0 && $globalCmpPrice > 0 && abs($branchCmpPrice - $globalCmpPrice) <= 1.0;
            if (($hasInputQual !== $hasProdQual || $hasInputColor !== $hasProdColor) && !$isSamePrice) {
                $sizeAdjustment -= 25.0;
            }

            // Order-independent sorted string similarity + original string similarity
            similar_text($inputTokenSorted, $p->_token_sorted, $sortedStrSim);
            similar_text($cleanInput, $p->_clean, $rawStrSim);
            $effectiveStrSim = max($rawStrSim, $sortedStrSim * 0.96);

            $priceBonus = $priceDiffRatio <= 0.02 ? 8.0 : ($priceDiffRatio <= 0.10 ? 4.0 : ($priceDiffRatio <= 0.20 ? 0.0 : -7.0));
            $bcBonus = $barcodePrefixMatch ? 8.0 : 0.0;

            $combinedScore = min(
                98.0,
                ($effectiveStrSim * 0.45) + ($diceOverlap * 45.0) + $priceBonus + $sizeAdjustment + $bcBonus
            );

            if ($combinedScore > $highestCombined) {
                $highestCombined = $combinedScore;
                $best = [
                    'product' => $p,
                    'score' => round($combinedScore, 1),
                    'price_diff_ratio' => $priceDiffRatio,
                ];
            }
        }

        return $best;
    }

    protected function sizesAreCompatible(array $sizesA, array $sizesB, float $priceDiffRatio = 1.0): bool
    {
        foreach ($sizesA as $a) {
            foreach ($sizesB as $b) {
                if ($a === $b) return true;
                $max = max($a, $b);
                $diffRatio = abs($a - $b) / $max;
                if ($max >= 50 && $diffRatio <= 0.08) {
                    return true; // Allow slight shrinkflation e.g. 145G vs 150G, 80G vs 85G (avoid 34 vs 36 clothing sizes)
                }
                if ($max >= 50 && $priceDiffRatio <= 0.02 && $diffRatio <= 0.15) {
                    return true; // Allow slightly wider shrinkflation (e.g. 90ML vs 80ML) when price is identical
                }
            }
        }
        return false;
    }

    protected function stripUnitSuffix(string $word): string
    {
        if (preg_match('/^(\d+(?:\.\d+)?)(G|ML|S)$/', $word, $m)) {
            return $m[1];
        }
        return $word;
    }

    protected function resolveComparablePrices(object $p, float $rawCost, float $rawPrice): array
    {
        $gCost = (float) ($p->cost_price ?? 0);
        if ($rawCost > 0 && $gCost > 0) {
            return ['branch' => $rawCost, 'global' => $gCost, 'type' => 'Beli'];
        }
        $gSell = (float) ($p->selling_price ?? 0);
        if ($rawPrice > 0 && $gSell > 0) {
            return ['branch' => $rawPrice, 'global' => $gSell, 'type' => 'Jual'];
        }
        return ['branch' => 0.0, 'global' => 0.0, 'type' => 'Beli'];
    }

    protected function pickClosestPriceCandidate(array $candidates, float $rawCost, float $rawPrice): array
    {
        $bestProd = $candidates[0];
        $lowestDiff = 999.0;
        foreach ($candidates as $c) {
            $prices = $this->resolveComparablePrices($c, $rawCost, $rawPrice);
            $diff = ($prices['branch'] > 0 && $prices['global'] > 0)
                ? abs($prices['branch'] - $prices['global']) / max($prices['branch'], $prices['global'])
                : 0.0;
            if ($diff < $lowestDiff) {
                $lowestDiff = $diff;
                $bestProd = $c;
            }
        }
        return ['product' => $bestProd, 'price_diff_ratio' => $lowestDiff === 999.0 ? 0.0 : $lowestDiff];
    }

    protected function formatSimilarityNote(object $p, float $rawCost, float $rawPrice, float $priceDiff, bool $isUomWarning): string
    {
        $prices = $this->resolveComparablePrices($p, $rawCost, $rawPrice);
        $gFmt = 'Rp ' . number_format($prices['global'], 0, ',', '.');
        $cFmt = 'Rp ' . number_format($prices['branch'], 0, ',', '.');
        $pct = round($priceDiff * 100, 1);
        $prefix = $isUomWarning ? '⚠️ Cek Beda Satuan: ' : 'Mirip Nama & Harga: ';
        return "{$prefix}'{$p->name}' ({$prices['type']} Global: {$gFmt} vs Cabang: {$cFmt}, Selisih {$pct}%).";
    }

    public function normalizeExactName(string $s): string
    {
        return preg_replace('/\s+/', ' ', strtoupper(trim(str_replace(["\r", "\n"], ' ', $s))));
    }

    public function normalizeCleanName(string $s): string
    {
        return $this->brandNormalizer->normalize($s);
    }

    protected function buildTokenSignature(string $cleanName): string
    {
        if ($cleanName === '') return '';
        $tokens = array_unique(explode(' ', $cleanName));
        sort($tokens);
        return implode(' ', $tokens);
    }

    protected function extractBrandWord(string $cleanName): string
    {
        foreach (explode(' ', $cleanName) as $t) {
            if (strlen($t) >= 2 && !ctype_digit($t)) return $t;
        }
        return '';
    }
}
