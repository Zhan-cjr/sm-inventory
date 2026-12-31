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
    private function makeMatcherWithProducts(array $catalog, ?string $resolvedSupplierId = null): BranchMigrationMatcherService
    {
        $sup = $this->createMock(BranchMigrationSupplierResolverService::class);
        $sup->method('resolve')->willReturn(['supplier_id' => $resolvedSupplierId, 'division_id' => null]);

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
        $bySupplierId = [];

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
                'supplier_id' => $item['supplier_id'] ?? null,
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
            $p->_strict_counts = $normalizer->extractStrictCounts($clean);
            $p->_colors = $normalizer->extractColors($clean);
            $p->_small_nums = $normalizer->extractSmallNumbers($clean);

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
            if (!empty($p->supplier_id)) {
                $bySupplierId[$p->supplier_id][] = $p;
            }
        }

        $setProp('indexed', true);
        $setProp('byBarcode', $byBarcode);
        $setProp('byExactName', $byExactName);
        $setProp('byCleanName', $byCleanName);
        $setProp('byTokenKey', $byTokenKey);
        $setProp('byBrandWord', $byBrandWord);
        $setProp('bySupplierId', $bySupplierId);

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
            ['barcode' => '55650040', 'name' => 'UI. SPON MANDI', 'cost' => 5000, 'price' => 6000],
            ['barcode' => '55650018', 'name' => 'UI. JARUM PENTUL K', 'cost' => 2000, 'price' => 2500],
        ]);

        // Different cost price (5500 vs 5000) -> should NOT merge
        $sponDiff = $matcher->matchRow('002001093', 'UI- SPON MANDI BESAR', 5500, 6500);
        $this->assertSame('NEW_PRODUCT', $sponDiff['match_type']);
        $this->assertSame('CREATE_NEW', $sponDiff['suggested_action']);

        // Identical cost price (5000 vs 5000, even if selling differs 6500 vs 6000) -> allowed to merge
        $sponSameCost = $matcher->matchRow('002001093', 'UI- SPON MANDI BESAR', 5000, 6500);
        $this->assertSame('SIMILARITY', $sponSameCost['match_type']);
        $this->assertSame('MERGE_AS_ALIAS', $sponSameCost['suggested_action']);
    }

    public function test_cost_price_and_pj_normalization_and_strict_sizes_and_flavors(): void
    {
        $matcher = $this->makeMatcherWithProducts([
            ['barcode' => '00900111', 'name' => 'MUKTI ROK SUTE LOVE TGN PJG', 'cost' => 35750, 'price' => 50500],
            ['barcode' => '89940641', 'name' => 'DODO BTL PAHE 2OZ', 'cost' => 18800, 'price' => 26400],
            ['barcode' => '00500111', 'name' => 'DN. SPON CUCI ISI 2', 'cost' => 7500, 'price' => 9000],
            ['barcode' => '89911111', 'name' => 'HINGS SINGLET 123B 34', 'cost' => 32666, 'price' => 40000],
            ['barcode' => '00300111', 'name' => 'ROTI SELAMAT COKLAT KACANG', 'cost' => 6375, 'price' => 7500],
            ['barcode' => '00300112', 'name' => 'ROTI SELAMAT REDVELVET CHEESE', 'cost' => 6460, 'price' => 7600],
        ]);

        // Cost price identical + PJ == PJG -> merges
        $muktiPj = $matcher->matchRow('31230999', 'MUKTI ROK SUTE LOVE TGN PJ', 35750, 50100);
        $this->assertSame('SIMILARITY', $muktiPj['match_type']);
        $this->assertSame('MERGE_AS_ALIAS', $muktiPj['suggested_action']);

        // 4OZ vs 2OZ -> blocked
        $oz = $matcher->matchRow('89940642', 'DODO BTL PAHE 4OZ', 19820, 24500);
        $this->assertSame('NEW_PRODUCT', $oz['match_type']);

        // ISI 3 vs ISI 2 -> blocked
        $isi = $matcher->matchRow('00500112', 'DN. SPON CUPIR ISI 3', 8000, 9800);
        $this->assertSame('NEW_PRODUCT', $isi['match_type']);

        // Clothing size 36 vs 34 -> blocked (no shrinkflation)
        $singlet = $matcher->matchRow('89911112', 'HINGS SINGLET 123B 36', 28420, 39900);
        $this->assertSame('NEW_PRODUCT', $singlet['match_type']);

        // Asymmetric flavor sets -> blocked
        $roti1 = $matcher->matchRow('00300201', 'ROTI COKLAT KEJU SELAMAT*', 5760, 7200);
        $this->assertSame('NEW_PRODUCT', $roti1['match_type']);

        $roti2 = $matcher->matchRow('00300202', 'ROTI COKLAT SELAMAT*', 5760, 7200);
        $this->assertSame('NEW_PRODUCT', $roti2['match_type']);

        $roti3 = $matcher->matchRow('00300203', 'ROTI DBL CHEESE SELAMAT*', 6000, 7500);
        $this->assertSame('NEW_PRODUCT', $roti3['match_type']);
    }

    public function test_shrinkflation_is_allowed_especially_when_price_is_identical(): void
    {
        $matcher = $this->makeMatcherWithProducts([
            ['barcode' => '8999999031107', 'name' => 'LUX TS 80 GREEN LILY FRESH/144', 'cost' => 3200, 'price' => 4500],
            ['barcode' => '8998009972461', 'name' => 'CAMPINA HULA DURIAN 80 CUP/24', 'cost' => 12000, 'price' => 15000],
        ]);

        $lux = $matcher->matchRow('899999931107', 'LUX TS 85 LILY FRESH', 3200, 4000);
        $this->assertSame('SIMILARITY', $lux['match_type']);
        $this->assertSame('MERGE_AS_ALIAS', $lux['suggested_action']);

        // Strict 82% threshold: borderline items with unnormalized extra tokens (e.g. HULA2 vs HULA) stay NEW_PRODUCT to avoid false merges
        $campina = $matcher->matchRow('89980114000343', 'CAMPINA 90ML HULA2 DURIAN CUP [24]', 12000, 15000);
        $this->assertSame('NEW_PRODUCT', $campina['match_type']);
    }

    public function test_conflicting_flavors_are_not_merged_while_same_flavor_synonyms_merge(): void
    {
        $matcher = $this->makeMatcherWithProducts([
            ['barcode' => '78669001', 'name' => 'REZA SCH 200 NANAS (24)', 'price' => 6500],
            ['barcode' => '78669011', 'name' => 'REZA CUP 150 BLUEBERRY (24)', 'price' => 6500],
            ['barcode' => '78669005', 'name' => 'REZA SCH 200 BLUEBERRY (24)', 'price' => 6500],
            ['barcode' => '7622210515278', 'name' => 'OREO MINI COKLAT SCH/10', 'cost' => 1500, 'price' => 2000],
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

        // Strict 82% threshold: extra suffix token (20.4G vs SCH) stays below 82%
        $oreo = $matcher->matchRow('7622201515278', 'OREO MINI CHOCOLATE 20.4GR [10]', 1500, 2000);
        $this->assertSame('NEW_PRODUCT', $oreo['match_type']);
    }

    public function test_tmb_prefix_matches_tm_global_product(): void
    {
        $matcher = $this->makeMatcherWithProducts([
            ['barcode' => '05600115', 'name' => 'TM LEM AIBON', 'cost' => 2573, 'price' => 3500],
        ]);

        $res = $matcher->matchRow('93301125', 'TMB. LEM AIBON', 2573, 3500);
        $this->assertSame('SIMILARITY', $res['match_type']);
        $this->assertSame('MERGE_AS_ALIAS', $res['suggested_action']);
    }

    public function test_tsml_prefix_matches_tsm_global_product(): void
    {
        $matcher = $this->makeMatcherWithProducts([
            ['barcode' => '022505444', 'name' => 'TSM. ESKAN JMB 4L', 'cost' => 16300, 'price' => 23000],
        ]);

        $res = $matcher->matchRow('00501000253', 'TSML ESKAN JMB 4L E24', 16300, 22000);
        $this->assertSame('SIMILARITY', $res['match_type']);
        $this->assertSame('MERGE_AS_ALIAS', $res['suggested_action']);
    }

    public function test_same_supplier_konsinyasi_matches_even_with_different_prefix(): void
    {
        $matcher = $this->makeMatcherWithProducts([
            ['barcode' => '05000011', 'name' => 'KRAOS KERUPUK UDANG 250G', 'cost' => 10000, 'price' => 12500, 'supplier_id' => 'sup-kraos'],
        ], 'sup-kraos');

        $res = $matcher->matchRow('00509999', 'KRS. KERUPUK UDANG 250GR', 10000, 12000, '[KB] KRAOS', 'KONSINYASI');
        $this->assertSame('SIMILARITY', $res['match_type']);
        $this->assertSame('MERGE_AS_ALIAS', $res['suggested_action']);
    }

    public function test_tasmal_overmatching_guards_color_small_numbers_and_no_supplier_score_boost(): void
    {
        $matcher = $this->makeMatcherWithProducts([
            ['barcode' => '1021120055', 'name' => 'TSM.HANGER KAWAT', 'cost' => 10500, 'price' => 14000, 'supplier_id' => 'sup-tsm'],
            ['barcode' => '02250508', 'name' => 'TSM. TOPLES KTK CNTK 500ML', 'cost' => 5000, 'price' => 7000, 'supplier_id' => 'sup-tsm'],
            ['barcode' => '1021120052', 'name' => 'TSM.CORONG PLS 12', 'cost' => 3450, 'price' => 5000, 'supplier_id' => 'sup-tsm'],
            ['barcode' => '1021120165', 'name' => 'TSM.PARUT SERUT', 'cost' => 11000, 'price' => 14000, 'supplier_id' => 'sup-tsm'],
            ['barcode' => '00800300804', 'name' => 'TSM.SUSUK GG KAYU SEGILIMA PLS', 'cost' => 5000, 'price' => 6000, 'supplier_id' => 'sup-tsm'],
        ], 'sup-tsm');

        // One-sided color WRN with different cost price -> blocked
        $hangerWrn = $matcher->matchRow('01000500173', 'TSML HANGER KAWAT WRN H06', 13200, 18500, '[KB] TASMAL .PD', 'KONSINYASI');
        $this->assertSame('NEW_PRODUCT', $hangerWrn['match_type']);

        // Different name + different cost price (no artificial +5 supplier bonus) -> blocked
        $toples = $matcher->matchRow('01000500312', 'TSML TOPLES KTK T192', 4750, 6600, '[KB] TASMAL .PD', 'KONSINYASI');
        $this->assertSame('NEW_PRODUCT', $toples['match_type']);

        // Small standalone number conflict (9 vs 12) -> blocked
        $corong = $matcher->matchRow('01000500375', 'TSML CORONG PLS 9 C64', 3150, 4500, '[KB] TASMAL .PD', 'KONSINYASI');
        $this->assertSame('NEW_PRODUCT', $corong['match_type']);

        // Strict 82% threshold: borderline items with extra code tokens (P119, S232) stay NEW_PRODUCT to avoid false merges
        $parut = $matcher->matchRow('01000500227', 'TSML PARUT SERUT P119', 11550, 16500, '[KB] TASMAL .PD', 'KONSINYASI');
        $this->assertSame('NEW_PRODUCT', $parut['match_type']);

        $susuk = $matcher->matchRow('01000500262', 'TSML SUSUK GG KAYU D PLS S232', 5000, 7000, '[KB] TASMAL .PD', 'KONSINYASI');
        $this->assertSame('NEW_PRODUCT', $susuk['match_type']);
    }

    public function test_strict_threshold_blocks_different_tasmal_items(): void
    {
        $matcher = $this->makeMatcherWithProducts([
            ['barcode' => '00800300324', 'name' => 'TSM. GAYUNG VEGA DX', 'cost' => 6850, 'price' => 9500, 'supplier_id' => 'sup-tsm'],
            ['barcode' => '1911260016', 'name' => 'TSM. SAPU PLS JARI', 'cost' => 14700, 'price' => 19500, 'supplier_id' => 'sup-tsm'],
            ['barcode' => '02665757', 'name' => 'TSM. SARINGAN SANTAN PLS 24', 'cost' => 6850, 'price' => 10000, 'supplier_id' => 'sup-tsm'],
        ], 'sup-tsm');

        $gayung = $matcher->matchRow('01000500382', 'TSML GAYUNG VEGA G18', 6850, 9600, '[KB] TASMAL .PD', 'KONSINYASI');
        $this->assertSame('NEW_PRODUCT', $gayung['match_type']);

        $sapu = $matcher->matchRow('010500145', 'TSML SAPU PLS SERONG', 14500, 20500, '[KB] TASMAL .PD', 'KONSINYASI');
        $this->assertSame('NEW_PRODUCT', $sapu['match_type']);

        $saringan = $matcher->matchRow('010500350', 'TSML SARINGAN SANTAN PLS S068', 6300, 8900, '[KB] TASMAL .PD', 'KONSINYASI');
        $this->assertSame('NEW_PRODUCT', $saringan['match_type']);
    }
}
