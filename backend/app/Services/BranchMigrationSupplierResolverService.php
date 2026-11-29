<?php

namespace App\Services;

use App\Models\Supplier;
use App\Models\SupplierDivision;
use Illuminate\Support\Facades\DB;

class BranchMigrationSupplierResolverService
{
    protected bool $indexed = false;
    protected array $suppliersById = [];
    protected array $suppliersByExact = [];
    protected array $suppliersByCore = [];
    protected array $suppliersByCompactCore = [];
    protected array $divisionsBySupplier = [];
    protected array $divisionsByCleanName = [];

    protected const GENERIC_WORDS = [
        'BERKAH', 'BAROKAH', 'SINAR', 'CAHAYA', 'MAKMUR', 'JAYA', 'ABADI',
        'MANDIRI', 'PUTRA', 'PUTRI', 'ANEKA', 'SUMBER', 'MITRA', 'SENTOSA',
        'PRIMA', 'UTAMA', 'SUKSES', 'MULIA', 'SEJAHTERA', 'NIAGA', 'INDAH',
        'DISTRIBUSI', 'NUSANTARA', 'INDONESIA', 'PERSADA', 'PRATAMA', 'GLOBAL',
        'LESTARI', 'INTI', 'MULTI', ' RAYA', 'RAYA', 'CITRA', 'BINTANG',
    ];

    /**
     * Trailing location, legal, or category descriptor tokens that often differ between legacy branches and master DB.
     */
    protected const OPTIONAL_TRAILING_WORDS = [
        'TBK', 'BANDUNG', 'BDG', 'CIMAHI', 'PASTEUR', 'SUKABUMI', 'CIANJUR', 'JAKARTA', 'JKT',
        'INDONESIA', 'INA', 'CORPINDO', 'MEGATRADING', 'INTERNUSA', 'INTERNATIONAL', 'INTERNASIONAL',
        'DISTRIBUSI', 'NUSANTARA', 'NIAGA', 'SAKTI', 'MANDIRI', 'SEJAHTERA', 'LESTARI',
        'MAINAN', 'ACESORIS', 'ACCESORIS', 'ACSESORIS', 'AKSESORIS', 'KOSMETIK', 'SNACK',
        'UNICHARM', 'M3',
    ];

    /**
     * Invalid values occasionally placed in supplier column in broken Excel rows (e.g. UOM codes).
     */
    protected const INVALID_SUPPLIER_TOKENS = [
        '-', '--', '0', 'PCS', 'PAK', 'PACK', 'BOX', 'DUS', 'KRT', 'LSN', 'LUSIN', 'RTG', 'BTL', 'SCH', 'SCT', 'KG', 'GR', 'ML',
    ];

    public function ensureIndexed(): void
    {
        if ($this->indexed) return;

        foreach (DB::table('suppliers')->select(['id', 'code', 'name', 'is_active'])->orderByDesc('is_active')->get() as $s) {
            $this->suppliersById[$s->id] = $s;
            $exact = $this->collapseSpaces(strtoupper((string) $s->name));
            $this->suppliersByExact[$exact] ??= $s;

            $core = $this->normalizeSupplierCore((string) $s->name);
            if ($core !== '') {
                $this->suppliersByCore[$core][] = $s;
                $compact = str_replace(' ', '', $core);
                if ($compact !== '') {
                    $this->suppliersByCompactCore[$compact][] = $s;
                }
            }
        }

        if (DB::getSchemaBuilder()->hasTable('supplier_divisions')) {
            foreach (DB::table('supplier_divisions')->select(['id', 'supplier_id', 'name'])->get() as $d) {
                $cleanDiv = $this->normalizeDivisionName((string) $d->name);
                if ($cleanDiv !== '') {
                    $this->divisionsBySupplier[$d->supplier_id][$cleanDiv] = $d;
                    $this->divisionsByCleanName[$cleanDiv][] = $d;
                }
            }
        }

        $this->indexed = true;
    }

    public function isValidRawSupplier(?string $raw): bool
    {
        $clean = $this->collapseSpaces(strtoupper(trim((string) $raw)));
        if ($clean === '' || strlen($clean) < 2) {
            return false;
        }
        return !in_array($clean, self::INVALID_SUPPLIER_TOKENS, true);
    }

    public function parseLegacySupplierString(?string $raw): array
    {
        $this->ensureIndexed();
        $full = $this->collapseSpaces(strtoupper(trim((string) $raw)));
        if (!$this->isValidRawSupplier($full)) {
            return ['full' => '', 'tag' => '', 'main_clean' => '', 'core' => '', 'division' => null];
        }

        // Support both [KB] and (KB) prefix tags
        $tag = '';
        if (preg_match('/^[\[\(]([A-Z0-9]{2,4})[\]\)]/', $full, $m)) {
            $tag = '[' . $m[1] . ']';
        }

        if (isset($this->suppliersByExact[$full])) {
            return [
                'full' => $full,
                'tag' => $tag,
                'main_clean' => $full,
                'core' => $this->normalizeSupplierCore($full),
                'division' => null,
            ];
        }

        $mainPart = preg_replace('/^[\[\(][A-Z0-9]{2,4}[\]\)]\s*\.?\s*/', '', $full);
        $division = null;

        // 1. Explicit @SUBDIVISI separator
        if (str_contains($mainPart, '@')) {
            [$mainPart, $divRaw] = array_pad(explode('@', $mainPart, 2), 2, '');
            $division = $this->cleanExtractedDivision($divRaw);
        }
        // 2. Trailing parentheses e.g. "ARTA BOGA CEMERLANG (FORMULA/TANGO)" or truncated "(KP"
        elseif (preg_match('/^(.+?)\s*\(([^)]+)\)?\s*$/', $mainPart, $pm)) {
            $candidateMain = trim($pm[1]);
            $candidateDiv = trim($pm[2]);
            if ($candidateMain !== '' && !preg_match('/^(PT|CV|TBK|PERSERO)$/i', $candidateDiv)) {
                $mainPart = $candidateMain;
                $division = $this->cleanExtractedDivision($candidateDiv);
            }
        }
        // 3. Trailing square bracket subdivision e.g. "BAROKAH [MAINAN]"
        elseif (preg_match('/^(.+?)\s*\[([^\]]+)\]\s*$/', $mainPart, $bm)) {
            $mainPart = trim($bm[1]);
            $division = $this->cleanExtractedDivision($bm[2]);
        }
        // 4. Slash subdivision e.g. "CV TRIKARYA ABADI / KAO"
        elseif (substr_count($mainPart, '/') === 1 && !preg_match('/\b(PT|CV)\s*$/', explode('/', $mainPart)[0])) {
            [$left, $right] = explode('/', $mainPart, 2);
            $leftCore = $this->normalizeSupplierCore($left);
            if ($leftCore !== '' && (isset($this->suppliersByCore[$leftCore]) || strlen($leftCore) >= 4) && trim($right) !== '') {
                $mainPart = $left;
                $division = $this->cleanExtractedDivision($right);
            }
        }

        // Special shorthand: "[FP] SMU NON FOOD" / "[FP] SMU FOOD" => SAYAP MAS UTAMA + division
        if (preg_match('/^SMU\s+(NON\s*FOOD|FOOD)\b/i', trim($mainPart), $smuMatch)) {
            $mainPart = 'SAYAP MAS UTAMA';
            $division = $division ?: $this->collapseSpaces(strtoupper($smuMatch[1]));
        } elseif (trim($mainPart) === 'SMU') {
            $mainPart = 'SAYAP MAS UTAMA';
        }

        $core = $this->normalizeSupplierCore(($tag ? $tag . ' ' : '') . $mainPart);
        $cleanMainTitle = trim(($tag ? $tag . ' ' : '') . $core);

        return [
            'full' => $full,
            'tag' => $tag,
            'main_clean' => $cleanMainTitle ?: $full,
            'core' => $core,
            'division' => $division,
        ];
    }

    protected function cleanExtractedDivision(string $rawDiv): ?string
    {
        $clean = $this->collapseSpaces(trim($rawDiv, " \t\n\r\0\x0B()[]/"));
        return $clean !== '' ? $clean : null;
    }

    public function resolve(?string $rawSupplier, array $overrides = []): array
    {
        $this->ensureIndexed();
        $rawKey = $this->collapseSpaces(strtoupper(trim((string) $rawSupplier)));
        if (!$this->isValidRawSupplier($rawKey)) {
            return ['supplier_id' => null, 'division_id' => null, 'parsed_division' => null, 'clean_supplier_name' => ''];
        }

        if (isset($overrides[$rawKey])) {
            $ov = $overrides[$rawKey];
            return [
                'supplier_id' => $ov['supplier_id'] ?? null,
                'division_id' => $ov['division_id'] ?? null,
                'parsed_division' => $ov['division_name'] ?? null,
                'clean_supplier_name' => $ov['clean_supplier_name'] ?? $rawKey,
            ];
        }

        $parsed = $this->parseLegacySupplierString($rawKey);
        $matchedSup = $this->suppliersByExact[$parsed['full']] ?? null;

        // 1. Exact Core Match
        if (!$matchedSup && $parsed['core'] !== '' && isset($this->suppliersByCore[$parsed['core']])) {
            $matchedSup = $this->pickByTag($this->suppliersByCore[$parsed['core']], $parsed['tag']);
        }

        // 2. Joined/Compound Word Core Match (e.g. BINASUKSES == BINA SUKSES, SENTRALSARI == SENTRAL SARI, TUMBAKMAS == TUMBAK MAS)
        if (!$matchedSup && $parsed['core'] !== '') {
            $compact = str_replace(' ', '', $parsed['core']);
            if ($compact !== '' && isset($this->suppliersByCompactCore[$compact])) {
                $matchedSup = $this->pickByTag($this->suppliersByCompactCore[$compact], $parsed['tag']);
            }
        }

        // 3. Internal [SM] Branch Supplier Match (e.g. "[SM] RAJAMANDALA" == "[SM] SELAMAT RAJAMANDALA")
        if (!$matchedSup && $parsed['tag'] === '[SM]' && $parsed['core'] !== '') {
            $smBranchKey = preg_replace('/^(SELAMAT|SM)\s+/', '', $parsed['core']);
            foreach ($this->suppliersByCore as $candCore => $supList) {
                $candSmKey = preg_replace('/^(SELAMAT|SM)\s+/', '', $candCore);
                if ($smBranchKey !== '' && $smBranchKey === $candSmKey) {
                    $matchedSup = $this->pickByTag($supList, '[SM]');
                    break;
                }
            }
        }

        // 4. Division Cross-Reference Match
        if (!$matchedSup && $parsed['division']) {
            $cleanDiv = $this->normalizeDivisionName($parsed['division']);
            foreach ($this->divisionsByCleanName[$cleanDiv] ?? [] as $divObj) {
                $parentSup = $this->suppliersById[$divObj->supplier_id] ?? null;
                if ($parentSup && $this->sharesIdentity($parsed['core'], $this->normalizeSupplierCore((string) $parentSup->name))) {
                    return [
                        'supplier_id' => $parentSup->id,
                        'division_id' => $divObj->id,
                        'parsed_division' => $parsed['division'],
                        'clean_supplier_name' => $parsed['main_clean'],
                    ];
                }
            }
        }

        // 5. Stripped Optional Suffix / Prefix Containment & Fuzzy Match
        if (!$matchedSup && $parsed['core'] !== '') {
            $matchedSup = $this->findFuzzySupplier($parsed['core'], $parsed['tag']);
        }

        $divisionId = ($matchedSup && $parsed['division'])
            ? $this->resolveDivisionUnderSupplier($matchedSup->id, $parsed['division'])
            : null;

        return [
            'supplier_id' => $matchedSup?->id,
            'division_id' => $divisionId,
            'parsed_division' => $parsed['division'],
            'clean_supplier_name' => $parsed['main_clean'],
        ];
    }

    public function resolveDivisionUnderSupplier(string $supplierId, string $rawDivision): ?string
    {
        $this->ensureIndexed();
        $cleanDiv = $this->normalizeDivisionName($rawDivision);
        if ($cleanDiv === '' || empty($this->divisionsBySupplier[$supplierId])) return null;

        if (isset($this->divisionsBySupplier[$supplierId][$cleanDiv])) {
            return $this->divisionsBySupplier[$supplierId][$cleanDiv]->id;
        }
        foreach ($this->divisionsBySupplier[$supplierId] as $divKey => $divObj) {
            similar_text($cleanDiv, $divKey, $sim);
            if ($sim >= 85.0) return $divObj->id;
        }
        return null;
    }

    public function findOrCreateDivision(string $supplierId, string $divisionName, ?string $branchId = null): string
    {
        $existingId = $this->resolveDivisionUnderSupplier($supplierId, $divisionName);
        if ($existingId) return $existingId;

        $cleanLabel = $this->collapseSpaces(strtoupper(trim($divisionName)));
        $div = SupplierDivision::create([
            'supplier_id' => $supplierId,
            'branch_id' => $branchId,
            'name' => $cleanLabel,
        ]);

        $this->divisionsBySupplier[$supplierId][$this->normalizeDivisionName($cleanLabel)] = (object) [
            'id' => $div->id, 'supplier_id' => $supplierId, 'name' => $cleanLabel,
        ];
        return $div->id;
    }

    public function isConsignmentPrefix(string $name): bool
    {
        return (bool) preg_match('/^\s*[\[\(](KB|KM|KH|KP|KT)[\]\)]/i', $name);
    }

    public function enforceConsignmentFlagsIfPrefixMatches(string $supplierId): void
    {
        $sup = Supplier::find($supplierId);
        if ($sup && $this->isConsignmentPrefix((string) $sup->name)) {
            if (!$sup->is_consignment || $sup->gr_requires_po) {
                $sup->updateQuietly([
                    'is_consignment' => true,
                    'gr_requires_po' => false,
                ]);
            }
        }
    }

    public function findOrCreateCleanSupplier(string $organizationId, string $cleanSupplierName): string
    {
        $this->ensureIndexed();
        $res = $this->resolve($cleanSupplierName);
        if (!empty($res['supplier_id'])) {
            $this->enforceConsignmentFlagsIfPrefixMatches($res['supplier_id']);
            return $res['supplier_id'];
        }

        $parsed = $this->parseLegacySupplierString($cleanSupplierName);
        $title = $parsed['main_clean'] ?: $this->collapseSpaces(strtoupper($cleanSupplierName));
        $isConsignment = $this->isConsignmentPrefix($title);

        $sup = Supplier::create([
            'organization_id' => $organizationId,
            'name' => $title,
            'is_active' => true,
            'is_consignment' => $isConsignment,
            'gr_requires_po' => !$isConsignment,
        ]);

        $this->indexed = false;
        return $sup->id;
    }

    protected function stripTrailingDescriptors(string $core): string
    {
        $words = explode(' ', $core);
        while (count($words) > 1 && in_array(end($words), self::OPTIONAL_TRAILING_WORDS, true)) {
            array_pop($words);
        }
        return implode(' ', $words);
    }

    protected function findFuzzySupplier(string $inputCore, string $tag): ?object
    {
        $strippedInput = $this->stripTrailingDescriptors($inputCore);
        $strippedInputCompact = str_replace(' ', '', $strippedInput);

        // Pass A: Exact match after stripping optional trailing city/legal/category descriptors
        // (e.g. "BINTANG MEGA MANDIRI BANDUNG" == "BINTANG MEGA MANDIRI", "TUMBAK MAS" == "TUMBAK MAS NIAGA SAKTI", "RAC" == "RAC ACESORIS")
        $bestStripped = null;
        $bestStrippedScore = 0.0;

        foreach ($this->suppliersByCore as $candCore => $supList) {
            $strippedCand = $this->stripTrailingDescriptors($candCore);
            $strippedCandCompact = str_replace(' ', '', $strippedCand);

            if ($strippedInput !== '' && ($strippedInput === $strippedCand || $strippedInputCompact === $strippedCandCompact)) {
                // Guard short 1-word generic matches (like "BERKAH", "SINAR", "CAHAYA") unless tag also matches and word is distinctive
                $wordCount = count(explode(' ', $strippedInput));
                if ($wordCount === 1 && in_array($strippedInput, self::GENERIC_WORDS, true)) {
                    continue;
                }
                if ($wordCount === 1 && strlen($strippedInput) <= 4 && !$this->hasMatchingTag($supList, $tag)) {
                    continue;
                }
                similar_text($inputCore, $candCore, $tieBreak);
                if ($tieBreak > $bestStrippedScore) {
                    $bestStrippedScore = $tieBreak;
                    $bestStripped = $this->pickByTag($supList, $tag);
                }
            }
        }

        if ($bestStripped) {
            return $bestStripped;
        }

        // Pass B: Distinctive token prefix match (e.g. "ENSEVAL PUTRA" -> "ENSEVAL PUTRA MEGATRADING", "SINARMAS" -> "SINARMAS DISTRIBUSI NUSANTARA")
        $inputTokens = explode(' ', $strippedInput);
        $distinctiveInput = array_values(array_filter($inputTokens, fn ($w) => strlen($w) >= 3 && !in_array($w, self::GENERIC_WORDS, true)));

        if (!empty($distinctiveInput)) {
            foreach ($this->suppliersByCore as $candCore => $supList) {
                if ($tag !== '' && !$this->hasMatchingTag($supList, $tag)) {
                    continue;
                }
                $candCompact = str_replace(' ', '', $candCore);
                $inCompact = str_replace(' ', '', $strippedInput);
                if (strlen($inCompact) >= 6 && (str_starts_with($candCompact, $inCompact) || str_starts_with($inCompact, $candCompact))) {
                    // Ensure at least 1 non-generic distinctive word is shared
                    $candTokens = explode(' ', $this->stripTrailingDescriptors($candCore));
                    $distinctiveCand = array_values(array_filter($candTokens, fn ($w) => strlen($w) >= 3 && !in_array($w, self::GENERIC_WORDS, true)));
                    if (empty($distinctiveCand) || !empty(array_intersect($distinctiveInput, $distinctiveCand))) {
                        return $this->pickByTag($supList, $tag);
                    }
                }
            }
        }

        // Pass C: High-confidence similarity match on distinctive tokens
        $best = null;
        $bestScore = 0.0;

        foreach ($this->suppliersByCore as $candCore => $supList) {
            $candDist = array_values(array_filter(explode(' ', $candCore), fn ($w) => strlen($w) >= 2 && !in_array($w, self::GENERIC_WORDS, true)));
            if (!empty($distinctiveInput) && !empty($candDist)) {
                $overlap = count(array_intersect($distinctiveInput, $candDist)) / max(count($distinctiveInput), count($candDist));
                if ($overlap < 0.65) {
                    similar_text(implode(' ', $distinctiveInput), implode(' ', $candDist), $distSim);
                    if ($distSim < 86.0) continue;
                }
            }
            similar_text($inputCore, $candCore, $sim);
            if ($sim >= 86.0 && $sim > $bestScore) {
                $bestScore = $sim;
                $best = $this->pickByTag($supList, $tag);
            }
        }
        return $best;
    }

    protected function hasMatchingTag(array $supList, string $tag): bool
    {
        if ($tag === '') return true;
        $bareTag = trim($tag, '[]()');
        foreach ($supList as $s) {
            if (preg_match('/^\s*[\[\(]' . preg_quote($bareTag, '/') . '[\]\)]/i', (string) $s->name)) {
                return true;
            }
        }
        return false;
    }

    protected function pickByTag(array $supList, string $tag): object
    {
        if ($tag !== '') {
            $bareTag = trim($tag, '[]()');
            foreach ($supList as $s) {
                if (preg_match('/^\s*[\[\(]' . preg_quote($bareTag, '/') . '[\]\)]/i', (string) $s->name)) {
                    return $s;
                }
            }
        }
        return $supList[0];
    }

    protected function sharesIdentity(string $coreA, string $coreB): bool
    {
        if ($coreA === '' || $coreB === '') return false;
        if ($coreA === $coreB || str_contains($coreA, $coreB) || str_contains($coreB, $coreA)) return true;
        similar_text($coreA, $coreB, $sim);
        return $sim >= 78.0;
    }

    public function normalizeSupplierCore(string $s): string
    {
        $s = strtoupper($s);
        // Strip leading [TAG] or (TAG), @division, /division, [bracket division], (parentheses division), and unclosed "("
        $s = preg_replace([
            '/^\s*[\[\(][A-Z0-9]{2,4}[\]\)]\s*\.?\s*/',
            '/@.*$/',
            '/\/.*$/',
            '/\[.*?\]/',
            '/\(.*?\)/',
            '/\([^)]*$/',
        ], ' ', $s);

        // Normalize common Indonesian distributor spelling & compound variations
        $replacements = [
            'COCA-COLA' => 'COCA COLA',
            'SENTRALSARI' => 'SENTRAL SARI',
            'PRIMASENTOSA' => 'PRIMA SENTOSA',
            'BINASUKSES' => 'BINA SUKSES',
            'TUMBAKMAS' => 'TUMBAK MAS',
            'TIGARAKSA' => 'TIGA RAKSA',
            'ANTARMITRA' => 'ANTAR MITRA',
            'ULTRAJAYA' => 'ULTRA JAYA',
            'DAIRYFOOD' => 'DAIRY FOOD',
            'BUANAMAS' => 'BUANA MANDIRI',
            'SEJAHTRA' => 'SEJAHTERA',
            'ANUGRAH' => 'ANUGERAH',
            'DARMA' => 'DHARMA',
            'QUININDO' => 'QUEENINDO',
            'PARAMITA' => 'PARAMITHA',
            'POKPHAND' => 'POKHPHAND',
            'KOSMETIKA' => 'KOSMETIK',
            'KOUNNA' => 'KOUNA',
            'PERPECT' => 'PERFECT',
            'JASA VENUS' => 'JAZA VENUS',
            'RAVANDA' => 'RAFANDA',
            'BROWNIS' => 'BROWNIES',
            'BACKERY' => 'BAKERY',
            'BAKERI' => 'BAKERY',
            'TELOR' => 'TELUR',
            'BELANJA BANDUNG' => 'BELANJAAN BANDUNG',
            'APL BANDUNG' => 'ANUGERAH PHARMINDO LESTARI',
        ];
        $s = str_replace(array_keys($replacements), array_values($replacements), $s);

        // Strip PT, CV, TBK, UD, PD, TOKO legal entity tokens anywhere
        $s = preg_replace('/\b(PT|CV|TB|TBK|UD|PD|TOKO)\b\.?/', ' ', $s);
        return $this->collapseSpaces(preg_replace('/[^A-Z0-9 ]/', ' ', $s));
    }

    public function normalizeDivisionName(string $s): string
    {
        $s = strtoupper(str_replace(['SILVERQUEN', 'SILVERQ'], ['SILVERQUEEN', 'SILVERQUEEN'], $s));
        return $this->collapseSpaces(preg_replace('/[^A-Z0-9 ]/', ' ', $s));
    }

    protected function collapseSpaces(string $s): string
    {
        return trim(preg_replace('/\s+/', ' ', $s));
    }
}
