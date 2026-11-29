<?php

namespace App\Services;

class BranchMigrationCommodityMatcherService
{
    /** @var array<string, list<object>> */
    protected array $byCommodityKey = [];

    public function reset(): void
    {
        $this->byCommodityKey = [];
    }

    /**
     * Register a global product into the canonical commodity index if it matches a known commodity pattern.
     */
    public function indexGlobalProduct(object $product): void
    {
        $key = $this->detectCommodityKey((string) $product->name, (float) ($product->selling_price ?? 0));
        if ($key !== null) {
            $this->byCommodityKey[$key][] = $product;
        }
    }

    /**
     * Attempt to match a legacy branch item to an existing global commodity product,
     * even when SKU, PLU, or barcode is completely different.
     */
    public function matchCommodity(string $rawName, float $rawPrice): ?object
    {
        $key = $this->detectCommodityKey($rawName, $rawPrice);
        if ($key === null || empty($this->byCommodityKey[$key])) {
            return null;
        }

        $candidates = $this->byCommodityKey[$key];
        $best = $candidates[0];
        $lowestDiff = PHP_FLOAT_MAX;

        foreach ($candidates as $cand) {
            $gPrice = (float) ($cand->selling_price ?? 0);
            $diff = ($rawPrice > 0 && $gPrice > 0) ? abs($rawPrice - $gPrice) : 0.0;
            if ($diff < $lowestDiff) {
                $lowestDiff = $diff;
                $best = $cand;
            }
        }

        return $best;
    }

    /**
     * Detect canonical commodity key for generic retail items (Galon, Gas Elpiji/LPG, Materai, Telur Ayam Negeri).
     * Returns null for regular packaged goods or accessories to prevent false positives.
     */
    public function detectCommodityKey(string $name, float $sellingPrice = 0.0): ?string
    {
        $u = strtoupper(trim(preg_replace('/\s+/', ' ', $name)));
        if ($u === '') {
            return null;
        }

        // 1. MATERAI / METERAI (10.000 / 6.000 / 3.000)
        if (preg_match('/\b(MATERAI|METERAI)\b/', $u)) {
            if (preg_match('/(6\.?000|6\s*RB)/', $u)) return 'COMMODITY:MATERAI_6000';
            if (preg_match('/(3\.?000|3\s*RB)/', $u)) return 'COMMODITY:MATERAI_3000';
            if (preg_match('/(10\.?000|10\s*RB|10\s*RIBU)/', $u) || ($sellingPrice >= 9000 && $sellingPrice <= 15000)) {
                return 'COMMODITY:MATERAI_10000';
            }
        }

        // 2. TELUR AYAM NEGERI / RAS / CURAH (Exclude snacks, noodles, omega/kampung/puyuh/retak, egg holders)
        if (preg_match('/\b(TELUR|TELOR)\b/', $u)) {
            $excludedEgg = '/\b(MIE|MI|KACANG|KCK|GARUDA|GABUS|JELY|JELLY|BAKUL|RAK|TEMPAT|TEPUNG|BUMBU|PUYUH|KAMPUNG|OMEGA|ASIN|RETAK|PECAH|6\'?S|10\'?S|15\'?S|SOGOOD)\b/';
            if (!preg_match($excludedEgg, $u) && preg_match('/\b(TELUR|TELOR)\s+AYAM\b/', $u)) {
                return 'COMMODITY:TELUR_AYAM_NEGERI';
            }
        }

        // 3. GAS ELPIJI / LPG (Refill/Isi Ulang vs Tabung+Isi; exclude lighters, regulators, portable stove canisters)
        if (preg_match('/\b(ELPIJI|LPG|BRIGHT\s*GAS|GAS)\b/', $u)) {
            $excludedGas = '/\b(KOREK|LIGHTER|REGULATOR|RGLTR|AMPER|AMPERE|SELANG|KOMPOR|HI[\-\s]?COOK|WONDER|TOKAI|PORTABLE|KALENG|220\s*G|235\s*G|250\s*G|KARET|SEAL|OBAT)\b/';
            if (!preg_match($excludedGas, $u)) {
                $isLpgExplicit = (bool) preg_match('/\b(ELPIJI|LPG|BRIGHT\s*GAS)\b/', $u);
                $isGasRefillPhrase = (bool) preg_match('/\b(GAS\s+ISI\s+ULANG|ISI\s+ULANG\s+GAS|GAS\s+3\s*KG|GAS\s+12\s*KG|GAS\s+5[\.,]5\s*KG)\b/', $u);

                if ($isLpgExplicit || $isGasRefillPhrase) {
                    $weight = '3KG';
                    if (preg_match('/\b12\s*KG\b/', $u)) {
                        $weight = '12KG';
                    } elseif (preg_match('/(5[\.,]5\s*KG|BRIGHT)/', $u)) {
                        $weight = '5_5KG';
                    }

                    $isTabung = preg_match('/\b(TABUNG|KOSONG|PERDANA)\b|\+\s*ISI/', $u)
                        || ($weight === '3KG' && $sellingPrice >= 100000);

                    return 'COMMODITY:LPG_' . $weight . '_' . ($isTabung ? 'TABUNG' : 'REFILL');
                }
            }
        }

        // 4. GALON AIR MINUM (Aqua, Amidis, Cleo, Le Minerale, Vit, Club, Pristine — Isi Ulang vs Galon Kosong)
        if (preg_match('/\bGALON\b/', $u)) {
            $excludedGalon = '/\b(EMBER|POMPA|TUTUP|TISU|TISSUE|KRAN|RAK|DISPENSER|SIKAT|DUDUKAN|GUCI)\b/';
            if (!preg_match($excludedGalon, $u)) {
                $brand = null;
                $normalizedBrandText = str_replace('LE MINERAL ', 'LE MINERALE ', $u . ' ');
                foreach (['AQUA', 'AMIDIS', 'CLEO', 'LE MINERALE', 'VIT', 'CLUB', 'PRISTINE', 'OASIS'] as $b) {
                    if (preg_match('/\b' . preg_quote($b, '/') . '\b/', $normalizedBrandText)) {
                        $brand = str_replace(' ', '_', $b);
                        break;
                    }
                }

                if ($brand !== null) {
                    $size = '19L';
                    if (preg_match('/\b15\s*(L|LT|LTR|LITER)\b/', $u)) {
                        $size = '15L';
                    } elseif (preg_match('/\b12\s*(L|LT|LTR|LITER)\b/', $u)) {
                        $size = '12L';
                    } elseif (preg_match('/\b(5|6)\s*(L|LT|LTR|LITER)\b/', $u)) {
                        $size = '5L';
                    } elseif (preg_match('/\b3\s*(L|LT|LTR|LITER)\b/', $u)) {
                        $size = '3L';
                    }

                    $hasRefillWord = (bool) preg_match('/\b(ISI\s*ULANG|REFILL|REFIL)\b/', $u);
                    $hasKosongWord = (bool) preg_match('/\b(KOSONG|BOTOL|PERDANA)\b/', $u);

                    if ($hasKosongWord || (!$hasRefillWord && $size === '19L' && $sellingPrice >= 35000)) {
                        $mode = 'KOSONG';
                    } else {
                        $mode = 'REFILL';
                    }

                    return "COMMODITY:GALON_{$brand}_{$size}_{$mode}";
                }
            }
        }

        return null;
    }
}
