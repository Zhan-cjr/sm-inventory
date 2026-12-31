<?php

namespace Tests\Unit;

use App\Services\BranchMigrationBrandNormalizer;
use App\Services\BranchMigrationCategoryResolverService;
use App\Services\BranchMigrationCommodityMatcherService;
use App\Services\BranchMigrationMatcherService;
use App\Services\BranchMigrationSupplierResolverService;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

class BranchMigrationMatcherServiceTest extends TestCase
{
    private function makeMatcherWithProducts(array $catalog): BranchMigrationMatcherService
    {
        $sup = $this->createMock(BranchMigrationSupplierResolverService::class);
        $sup->method('resolve')->willReturn(['supplier_id' => null, 'division_id' => null]);

        $cat = $this->createMock(BranchMigrationCategoryResolverService::class);
        $cat->method('resolve')->willReturn(['category_id' => null, 'sub_category' => null]);

        $com = $this->createMock(BranchMigrationCommodityMatcherService::class);
        $com->method('matchCommodity')->willReturn(null);

        $normalizer = new BranchMigrationBrandNormalizer();
        $matcher = new BranchMigrationMatcherService($sup, $cat, $com, $normalizer);

        $ref = new ReflectionClass($matcher);
        $setProp = function (string $name, mixed $val) use ($ref, $matcher): void {
            $prop = $ref->getProperty($name);
            $prop->setValue($matcher, $val);
        };

        $byBarcode = [];
        $byExactName = [];
        $byCleanName = [];
        $byTokenKey = [];
        $byBrandWord = [];

        $buildTokenSig = $ref->getMethod('buildTokenSignature');
        $extractBrand = $ref->getMethod('extractBrandWord');

        foreach ($catalog as $idx => $item) {
            $p = (object) [
                'id' => $item['id'] ?? ('prod-' . ($idx + 1)),
                'sku' => $item['sku'] ?? ('SKU-' . ($idx + 1)),
                'barcode' => $item['barcode'],
                'name' => $item['name'],
                'selling_price' => $item['price'],
                'cost_price' => $item['cost'] ?? $item['price'],
                'category_id' => null,
                'sub_category' => null,
                'supplier_id' => null,
                'supplier_division_id' => null,
            ];

            $exact = $matcher->normalizeExactName($p->name);
            $clean = $matcher->normalizeCleanName($p->name);
            $tokenKey = $buildTokenSig->invoke($matcher, $clean);
            $words = array_values(array_filter(explode(' ', $clean), fn ($w) => strlen($w) > 1));

            $p->_clean = $clean;
            $p->_token_sorted = $tokenKey;
            $p->_words = $words;
            $p->_bare_words = array_map(function ($w) {
                return preg_match('/^(\d+(?:\.\d+)?)(G|ML|S)$/', $w, $m) ? $m[1] : $w;
            }, $words);
            $p->_sizes = $normalizer->extractComparableSizes($clean);
            $p->_qual_sizes = $normalizer->extractQualitativeSizes($clean);
            $p->_flavors = $normalizer->extractFlavors($clean);

            $bc = trim((string) $p->barcode);
            if ($bc !== '') {
                $byBarcode[$bc] ??= $p;
                if (ctype_digit($bc) && str_starts_with($bc, '0')) {
                    $noZero = ltrim($bc, '0');
                    if ($noZero !== '') $byBarcode[$noZero] ??= $p;
                }
            }

            if ($exact !== '') $byExactName[$exact][] = $p;
            if ($clean !== '') {
                $byCleanName[$clean][] = $p;
                $brand = $extractBrand->invoke($matcher, $clean);
                if (strlen($brand) >= 2) {
                    $byBrandWord[$brand][] = $p;
                }
            }
            if ($tokenKey !== '') $byTokenKey[$tokenKey][] = $p;
        }

        $setProp('indexed', true);
        $setProp('byBarcode', $byBarcode);
        $setProp('byExactName', $byExactName);
        $setProp('byCleanName', $byCleanName);
        $setProp('byTokenKey', $byTokenKey);
        $setProp('byBrandWord', $byBrandWord);

        return $matcher;
    }

    public function test_conflicting_qualitative_sizes_are_not_merged(): void
    {
        $matcher = $this->makeMatcherWithProducts([
            ['barcode' => '55650012', 'name' => 'UI. ASETON B', 'price' => 10000],
            ['barcode' => '00900209', 'name' => 'MUKTI SGLT SALSABILA WRN PLS M', 'price' => 4000],
            ['barcode' => '00960044', 'name' => 'MUKTI ST TRALALA PDK', 'price' => 27500],
        ]);

        $aseton = $matcher->matchRow('002001092', 'UI- ASETON KECIL', 6500, 8200);
        $this->assertSame('NEW_PRODUCT', $aseton['match_type']);
        $this->assertSame('CREATE_NEW', $aseton['suggested_action']);

        $muktiSize = $matcher->matchRow('31230620', 'MUKTI SGLT SALSABILA WRN PLS S', 3000, 3800);
        $this->assertSame('NEW_PRODUCT', $muktiSize['match_type']);
        $this->assertSame('CREATE_NEW', $muktiSize['suggested_action']);

        $muktiLen = $matcher->matchRow('31230145', 'MUKTI ST TRALALA PJG KCG', 22000, 28200);
        $this->assertSame('NEW_PRODUCT', $muktiLen['match_type']);
        $this->assertSame('CREATE_NEW', $muktiLen['suggested_action']);
    }

    public function test_one_sided_qualitative_size_requires_identical_price_to_merge(): void
    {
        $matcher = $this->makeMatcherWithProducts([
            ['barcode' => '55650040', 'name' => 'UI. SPON MANDI', 'price' => 6000],
            ['barcode' => '55650018', 'name' => 'UI. JARUM PENTUL K', 'price' => 2500],
        ]);

        // Different price (6500 vs 6000) -> should NOT merge
        $spon = $matcher->matchRow('002001093', 'UI- SPON MANDI BESAR', 5000, 6500);
        $this->assertSame('NEW_PRODUCT', $spon['match_type']);
        $this->assertSame('CREATE_NEW', $spon['suggested_action']);

        // Identical price (2500 vs 2500) -> allowed to merge
        $jarum = $matcher->matchRow('00501000639', 'UI- JARUM PENTUL BULAT', 1800, 2500);
        $this->assertSame('SIMILARITY', $jarum['match_type']);
        $this->assertSame('MERGE_AS_ALIAS', $jarum['suggested_action']);
    }

    public function test_shrinkflation_is_allowed_especially_when_price_is_identical(): void
    {
        $matcher = $this->makeMatcherWithProducts([
            ['barcode' => '8999999031107', 'name' => 'LUX TS 80 GREEN LILY FRESH/144', 'price' => 4500],
            ['barcode' => '8998009972461', 'name' => 'CAMPINA HULA DURIAN 80 CUP/24', 'price' => 15000],
        ]);

        $lux = $matcher->matchRow('899999931107', 'LUX TS 85 LILY FRESH', 3200, 4000);
        $this->assertSame('SIMILARITY', $lux['match_type']);
        $this->assertSame('MERGE_AS_ALIAS', $lux['suggested_action']);

        $campina = $matcher->matchRow('89980114000343', 'CAMPINA 90ML HULA2 DURIAN CUP [24]', 12000, 15000);
        $this->assertSame('SIMILARITY', $campina['match_type']);
        $this->assertSame('MERGE_AS_ALIAS', $campina['suggested_action']);
    }

    public function test_conflicting_flavors_are_not_merged_while_same_flavor_synonyms_merge(): void
    {
        $matcher = $this->makeMatcherWithProducts([
            ['barcode' => '78669001', 'name' => 'REZA SCH 200 NANAS (24)', 'price' => 6500],
            ['barcode' => '78669011', 'name' => 'REZA CUP 150 BLUEBERRY (24)', 'price' => 6500],
            ['barcode' => '78669005', 'name' => 'REZA SCH 200 BLUEBERRY (24)', 'price' => 6500],
            ['barcode' => '7622210515278', 'name' => 'OREO MINI COKLAT SCH/10', 'price' => 2000],
        ]);

        $arbein = $matcher->matchRow('000078669004', 'REZA 200GR SCH ARBEIN [24]', 5000, 6500);
        $this->assertSame('NEW_PRODUCT', $arbein['match_type']);
        $this->assertSame('CREATE_NEW', $arbein['suggested_action']);

        $cherry = $matcher->matchRow('00400600005', 'REZA 150GR CUP CERRY', 5000, 6500);
        $this->assertSame('NEW_PRODUCT', $cherry['match_type']);
        $this->assertSame('CREATE_NEW', $cherry['suggested_action']);

        // Leading zero barcode still matches exact barcode
        $blueberry = $matcher->matchRow('00078669005', 'REZA 200GR SCH BLUEBERRY [24]', 5000, 6500);
        $this->assertSame('EXACT_BARCODE', $blueberry['match_type']);

        // Same flavor synonym (CHOCOLATE == COKLAT) still merges
        $oreo = $matcher->matchRow('7622201515278', 'OREO MINI CHOCOLATE 20.4GR [10]', 1500, 2000);
        $this->assertSame('SIMILARITY', $oreo['match_type']);
        $this->assertSame('MERGE_AS_ALIAS', $oreo['suggested_action']);
    }
}
