<?php

namespace App\Services;

class BranchMigrationBrandNormalizer
{
    /**
     * Leading national brand abbreviations & multi-word brands mapped to canonical single-word brand tokens.
     * Both branch items ("SK ROYALE...") and global items ("SO KLIN ROYALE...") normalize to "SOKLIN ROYALE...".
     */
    protected const LEADING_BRAND_PATTERNS = [
        '/^(SO\s*KLIN|SOKLIN|SK)\b/' => 'SOKLIN',
        '/^(FRISIAN\s*FLAG|BENDERA|FF)\b/' => 'FRISIANFLAG',
        '/^(KHONG\s*GUAN|KHONGGUAN|KG)\b/' => 'KHONGGUAN',
        '/^(DUA\s*KELINCI|DUAKELINCI|DK)\b/' => 'DUAKELINCI',
        '/^(INDOFOOD|IF)\b/' => 'INDOFOOD',
        '/^(NISSIN|NS)\b/' => 'NISSIN',
        '/^(MONDE|MD)\b/' => 'MONDE',
        '/^(SERENA|SR)\b/' => 'SERENA',
        '/^(TROPICANA\s*SLIM(\s*SWEETENER)?|TS\s+SWEET)\b/' => 'TROPICANASLIM',
        '/^(SILVER\s*QUEEN|SILVERQUEEN|SILVERQ|SQ)\b/' => 'SILVERQUEEN',
        '/^(CHUPA\s*CHUPS?|CHUPACHUPS|CHUPAC)\b/' => 'CHUPACHUPS',
        '/^(CASABLANCA|CASSABLANCA|CASABL)\b/' => 'CASABLANCA',
        '/^(HEAD\s*&?\s*SHOULDERS?|HEAD\s*&\s*S|H\s*&\s*S)\b/' => 'HEADSHOULDERS',
        '/^(JOHNSON\'?S?(\s*BABY)?|JOHN)\b/' => 'JOHNSONS',
        '/^(FRES(H)?\s*&?\s*NAT(URAL)?|FN)\b/' => 'FRESNATURAL',
        '/^(MUSTIKA\s*RATU|M\.?\s*RATU)\b/' => 'MUSTIKARATU',
        '/^(TAO\s*KAE\s*NOI|TKN)\b/' => 'TAOKAENOI',
        '/^(WONG\s*COCO|WONGCOCO|WCC)\b/' => 'WONGCOCO',
        '/^PB\s+(LULUR|SABUN|BODY|HB|LOTION)\b/' => 'PURBASARI $1',
        '/^SC\s+EXACTA\b/' => 'SCHICK EXACTA',
        '/^(NYAM[\s\-]*NYAM|NYAM2)\b/' => 'NYAMNYAM',
        '/^(DEE[\s\-]*DEE|DEE2)\b/' => 'DEEDEE',
        '/^(NANO[\s\-]*NANO|NANO2)\b/' => 'NANONANO',
        '/^(HULA[\s\-]*HULA|HULA2)\b/' => 'HULAHULA',
        '/^(KOEPOE[\s\-]*KOEPOE|KOEPOE2)\b/' => 'KOEPOE',
        '/^(CHOKI[\s\-]*CHOKI)\b/' => 'CHOKICHOKI',
        '/^(BENG[\s\-]*BENG)\b/' => 'BENGBENG',
        '/^(GOOD\s*DAY|GOODDAY)\b/' => 'GOODDAY',
        '/^(GOOD\s*TIME|GOODTIME)\b/' => 'GOODTIME',
        '/^(COCA[\s\-]*COLA)\b/' => 'COCACOLA',
        '/^(CAP\s*LANG|CAPLANG)\b/' => 'CAPLANG',
        '/^(CAP\s*BADAK)\b/' => 'CAPBADAK',
        '/^(CAP\s*ENA+K)\b/' => 'CAPENAAK',
        '/^(CAP\s*SAPI)\b/' => 'CAPSAPI',
        '/^(CAP\s*KAKI\s*TIGA|CAP\s*K3|LARUTAN\s*KAKI\s*TIGA)\b/' => 'CAPKAKITIGA',
        '/^(TEH\s*PUCUK(\s*HARUM)?|PUCUK\s*HARUM)\b/' => 'TEHPUCUK',
        '/^(TEH\s*BOTOL\s*SOSRO|SOSRO\s*TEH\s*BOTOL)\b/' => 'SOSRO',
        '/^(TEH\s*KOTAK|ULTRA\s*TEH\s*KOTAK)\b/' => 'ULTRATEHKOTAK',
        '/^(LE\s*MINERALE?)\b/' => 'LEMINERALE',
        '/^(BEAR\s*BRAND)\b/' => 'BEARBRAND',
        '/^(BLUE\s*BAND|BLUEBAND)\b/' => 'BLUEBAND',
        '/^(SARI\s*ROTI)\b/' => 'SARIROTI',
        '/^(SARI\s*WANGI|SARIWANGI)\b/' => 'SARIWANGI',
        '/^(SARI\s*AYU|SARIAYU)\b/' => 'SARIAYU',
        '/^(TOLAK\s*ANGIN)\b/' => 'TOLAKANGIN',
        '/^(TOLAK\s*LINU)\b/' => 'TOLAKLINU',
        '/^(MIE\s*SEDA+P|SEDA+P\s*MIE)\b/' => 'MIESEDAAP',
        '/^(SEDA+P)\b/' => 'SEDAAP',
        '/^(MAMA\s*LIME)\b/' => 'MAMALIME',
        '/^(MAMA\s*LEMON)\b/' => 'MAMALEMON',
        '/^(MAMA\s*SUKA|MAMASUKA)\b/' => 'MAMASUKA',
        '/^(MY\s*BABY)\b/' => 'MYBABY',
        '/^(MY\s*ROTI|MYROTI)\b/' => 'MYROTI',
        '/^(BABY\s*HAPPY)\b/' => 'BABYHAPPY',
        '/^(MAMY\s*POKO|MAMYPOKO)\b/' => 'MAMYPOKO',
        '/^(SUN\s*KARA|SUNKARA)\b/' => 'SUNKARA',
        '/^(CLOSE[\s\-]*UP|CLOSEUP)\b/' => 'CLOSEUP',
        '/^(GLOW\s*&?\s*LOVELY|FAIR\s*&?\s*LOVELY)\b/' => 'GLOWLOVELY',
        '/^(CLEAN\s*&?\s*CLEAR)\b/' => 'CLEANCLEAR',
        '/^(FRESH\s*CARE|FRESHCARE)\b/' => 'FRESHCARE',
        '/^(SAFE\s*CARE|SAFECARE)\b/' => 'SAFECARE',
        '/^(BYE[\s\-]*BYE\s*FEVER)\b/' => 'BYEBYEFEVER',
        '/^(RED\s*BULL?|REDBUL)\b/' => 'REDBULL',
        '/^(YOU\s*C[\s\-]*1000)\b/' => 'YOUC1000',
        '/^(POCARI(\s*SWEAT)?)\b/' => 'POCARISWEAT',
        '/^(HYDRO\s*COCO)\b/' => 'HYDROCOCO',
        '/^(HELLO\s*PANDA)\b/' => 'HELLOPANDA',
        '/^(TINI\s*WINI\s*BITI)\b/' => 'TINIWINIBITI',
        '/^(TONG\s*TJI)\b/' => 'TONGTJI',
        '/^(ROSE\s*BRAND)\b/' => 'ROSEBRAND',
        '/^(KAPAL\s*API)\b/' => 'KAPALAPI',
        '/^(TORABIKA|TORA\s*BIKA)\b/' => 'TORABIKA',
        '/^(TORA\s*CAFE|TORACAFE)\b/' => 'TORACAFE',
        '/^(LUWAK\s*WHITE\s*KOFFIE|LUWAK\s*WHITE\s*COFFEE)\b/' => 'LUWAKWHITEKOFFIE',
        '/^(ADEM\s*SARI)\b/' => 'ADEMSARI',
        '/^(KUKU\s*BIMA)\b/' => 'KUKUBIMA',
        '/^(EXTRA\s*JOSS|EXTRAJOSS)\b/' => 'EXTRAJOSS',
        '/^(KRATING\s*DAENG|KRATINGDAENG)\b/' => 'KRATINGDAENG',
        '/^(SUPER\s*PELL|SUPERPELL)\b/' => 'SUPERPELL',
        '/^(SUPER\s*SOL|SUPERSOL)\b/' => 'SUPERSOL',
        '/^(SUPER\s*BUBUR)\b/' => 'SUPERBUBUR',
        '/^(MIE\s*GELAS|MIGELAS)\b/' => 'MIGELAS',
        '/^(POP\s*MIE)\b/' => 'POPMIE',
        '/^(SARIMI|SARI\s*MIE)\b/' => 'SARIMI',
        '/^(GREEN\s*FIELDS?|GREENFIELDS?)\b/' => 'GREENFIELDS',
        '/^(CIMORY)\b/' => 'CIMORY',
        '/^(LIFEBOUY|LIFEBUOY)\b/' => 'LIFEBUOY',
        '/^(GILLETE|GILLETTE)\b/' => 'GILLETTE',
        '/^(ORAL[\s\-]*B)\b/' => 'ORALB',
        '/^(FISHERMAN\'?S?(\s*FRIEND)?)\b/' => 'FISHERMAN',
        '/^(DEL\s*MONTE|DELMONTE)\b/' => 'DELMONTE',
        '/^(VAN\s*HOUTEN|VANHOUTEN)\b/' => 'VANHOUTEN',
        '/^(DUA\s*BELIBIS)\b/' => 'DUABELIBIS',
        '/^(CAKRA\s*KEMBAR|TERIGU\s*CAKRA\s*KEMBAR)\b/' => 'CAKRAKEMBAR',
        '/^(SEGITIGA\s*BIRU|SEGI\s*TIGA\s*BIRU|TERIGU\s*SEGI\s*TIGA\s*BIRU|TERIGU\s*SEGITIGA\s*BIRU)\b/' => 'SEGITIGABIRU',
        '/^(KUNCI\s*BIRU|TERIGU\s*KUNCI\s*BIRU)\b/' => 'KUNCIBIRU',
    ];

    /**
     * Token-level abbreviation & spelling map applied uniformly to both global and branch product names.
     */
    protected const TOKEN_SYNONYMS = [
        'CKLT' => 'COKLAT',
        'CKT' => 'COKLAT',
        'CKL' => 'COKLAT',
        'CHOCO' => 'COKLAT',
        'CHOC' => 'COKLAT',
        'CHOCOLATE' => 'COKLAT',
        'CHOCHOLATE' => 'COKLAT',
        'CERRY' => 'CHERRY',
        'STRWB' => 'STRAWBERRY',
        'STRW' => 'STRAWBERRY',
        'STRB' => 'STRAWBERRY',
        'STRAW' => 'STRAWBERRY',
        'STR' => 'STRAWBERRY',
        'STROBERI' => 'STRAWBERRY',
        'STRAWBERY' => 'STRAWBERRY',
        'STOBERI' => 'STRAWBERRY',
        'ORGNL' => 'ORIGINAL',
        'ORG' => 'ORIGINAL',
        'ORI' => 'ORIGINAL',
        'VAN' => 'VANILLA',
        'VANILA' => 'VANILLA',
        'CHESEE' => 'CHEESE',
        'BWG' => 'BAWANG',
        'PDS' => 'PEDAS',
        'GRG' => 'GORENG',
        'BKR' => 'BAKAR',
        'PNGGNG' => 'PANGGANG',
        'AYM' => 'AYAM',
        'KCL' => 'KECIL',
        'BSR' => 'BESAR',
        'SDG' => 'SEDANG',
        'JMB' => 'JUMBO',
        'JB' => 'JUMBO',
        'SPC' => 'SPECIAL',
        'SPCL' => 'SPECIAL',
        'SPESIAL' => 'SPECIAL',
        'REG' => 'REGULER',
        'REGULAR' => 'REGULER',
        'EXT' => 'EXTRA',
        'EX' => 'EXTRA',
        'XTRA' => 'EXTRA',
        'REFF' => 'REF',
        'REFILL' => 'REF',
        'REFIL' => 'REF',
        'BOTOL' => 'BTL',
        'POUCH' => 'PCH',
        'SACHET' => 'SCH',
        'SACH' => 'SCH',
        'SCT' => 'SCH',
        'RENCENG' => 'RC',
        'SHAMPOO' => 'SH',
        'SHAMPO' => 'SH',
        'SHP' => 'SH',
        'CONDITIONER' => 'CND',
        'COND' => 'CND',
        'POWDER' => 'PWD',
        'LIQUID' => 'LIQ',
        'PEWANGI' => 'PWG',
        'SOFTENER' => 'SFT',
        'SAMBAL' => 'SBL',
        'SMBL' => 'SBL',
        'KECAP' => 'KC',
        'KCP' => 'KC',
        'MRH' => 'MERAH',
        'BRU' => 'BIRU',
        'HJU' => 'HIJAU',
        'KNG' => 'KUNING',
        'PTH' => 'PUTIH',
        'HTM' => 'HITAM',
    ];

    public function normalize(string $rawName): string
    {
        $s = strtoupper(trim(str_replace(["\r", "\n", "\t"], ' ', $rawName)));
        if ($s === '') {
            return '';
        }

        // Strip leading @ marker or internal branch transfer prefix (e.g. "RJM-DEL MONTE", "@AQUA")
        $s = ltrim($s, '@ ');
        $s = preg_replace('/^RJM[\.\-\s]+/', '', $s);

        // Normalize house/consignment prefixes consistently
        $s = preg_replace(
            ['/^(TSML\.|TSML\s+|TSML(?=[A-Z])|TSL\.|TSL\s+|TSM\.|TSM\s+)/', '/^(TM\.|TM\s+|TMA\.|TMA\s+|TMB\.|TMB\s+|TMP\.|TMP\s+)/', '/^BERKAH\s+/'],
            ['TSM ', 'TM ', 'BS '],
            $s
        );

        // Strip carton pack suffixes like "(24)", "[12]", "/48", "/6X12", "###" before brand/size normalization
        $s = preg_replace([
            '/\[(\d+[X\*]?\d*)\]/',
            '/\((\d+[X\*]?\d*)\)/',
            '/\/\s*\d+([X\*]\d+)?\s*$/',
            '/#+/',
        ], ' ', $s);

        // Expand shorthand packaging hyphens: "R-400" => "REF 400", "B-100" => "BTL 100", "C-189" => "CAN 189", "SCH-6" => "SCH 6S"
        $s = preg_replace([
            '/\bR-(\d+)/',
            '/\bB-(\d+)/',
            '/\bC-(\d+)/',
            '/\b(SCH|SCT|RC)-(\d+)\b/',
        ], [
            'REF $1',
            'BTL $1',
            'CAN $1',
            'SCH $2S',
        ], $s);

        // Collapse spaces before leading brand expansion
        $s = trim(preg_replace('/\s+/', ' ', $s));

        // Expand leading national brand abbreviations & compound brands
        foreach (self::LEADING_BRAND_PATTERNS as $pattern => $replacement) {
            if (preg_match($pattern, $s)) {
                $s = preg_replace($pattern, $replacement, $s, 1);
                break;
            }
        }

        // Multi-word product category phrases -> canonical short tokens
        $s = preg_replace([
            '/\bBODY\s+WASH\b/',
            '/\b(FACIAL|FACE)\s+(WASH|FOAM)\b/',
            '/\b(BAR|TOILET|BEAUTY)\s+SOAP\b/',
            '/\bHAND\s*&?\s*BODY(\s+LOTION)?\b/',
            '/\bPASTA\s+GIGI\b/',
            '/\bTOOTH\s*PASTE\b/',
            '/\bSIKAT\s+GIGI\b/',
            '/\bTOOTH\s*BRUSH\b/',
            '/\bPEMBERSIH\s+LANTAI\b/',
            '/\bROLL[\s\-]*ON\b/',
            '/\bANTI\s+DANDRUFF?\b/',
            '/\bHAIR\s*FALL\b/',
            '/\bKECAP\s+MANIS\b/',
            '/\bKC\s+MN\b/',
            '/\bSUSU\s+KENTAL\s+MANIS\b/',
            '/\bKENTAL\s+MANIS\b/',
            '/\bFULL\s+CREAM\b/',
        ], [
            'BW',
            'FW',
            'BS',
            'HBL',
            'PG',
            'PG',
            'TB',
            'TB',
            'PL',
            'RO',
            'AD',
            'HF',
            'KC MANIS',
            'KC MANIS',
            'SKM',
            'SKM',
            'FC',
        ], $s);

        // Convert decimal commas in sizes "1,5L" -> "1.5L", "22,5G" -> "22.5G", multipack "2*225" -> "2X225"
        $s = preg_replace('/(\d),(\d)/', '$1.$2', $s);
        $s = preg_replace('/(\d+)\s*\*\s*(\d+)/', '$1X$2', $s);

        // Canonicalize measurement units so 110GR == 110G == 110GRAM, 2LT == 2LTR == 2L, 12PCS == 12'S == 12S
        $s = preg_replace([
            '/\b(\d+(?:\.\d+)?)\s*(GRAM|GRM|GR|G)\b/',
            '/\b(\d+(?:\.\d+)?)\s*(ML|CC)\b/',
            '/\b(\d+(?:\.\d+)?)\s*(LITER|LTR|LT|L)\b/',
            '/\b(\d+(?:\.\d+)?)\s*KG\b/',
            '/\b(\d+)\s*\'?S\b/',
            '/\b(\d+)\s*(PCS|PC|PADS|PAD|BTR)\b/',
        ], [
            '$1G',
            '$1ML',
            '$1L',
            '$1KG',
            '$1S',
            '$1S',
        ], $s);

        // Clean remaining punctuation
        $s = preg_replace('/[^A-Z0-9\. ]/', ' ', $s);
        $rawTokens = array_filter(explode(' ', $s), fn ($t) => $t !== '' && $t !== '.');

        $finalTokens = [];
        foreach ($rawTokens as $tok) {
            $tok = trim($tok, '.');
            if ($tok === '') continue;
            $finalTokens[] = self::TOKEN_SYNONYMS[$tok] ?? $tok;
        }

        return implode(' ', $finalTokens);
    }

    /**
     * Extract comparable numeric size values (in base G/ML units where applicable) to reward matching sizes and penalize conflicting sizes.
     *
     * @return int[]
     */
    public function extractComparableSizes(string $normalizedName): array
    {
        $sizes = [];
        foreach (explode(' ', $normalizedName) as $tok) {
            if (preg_match('/^(\d+(?:\.\d+)?)(G|ML)$/', $tok, $m)) {
                $val = (int) round((float) $m[1]);
                if ($val >= 5) $sizes[] = $val;
            } elseif (preg_match('/^(\d+(?:\.\d+)?)(KG|L)$/', $tok, $m)) {
                $val = (int) round(((float) $m[1]) * 1000);
                if ($val >= 100) $sizes[] = $val;
            } elseif (ctype_digit($tok)) {
                $val = (int) $tok;
                if ($val >= 15 && $val <= 5000 && $val !== 1000) {
                    $sizes[] = $val;
                }
            }
        }
        return array_values(array_unique($sizes));
    }

    /**
     * Extract canonical qualitative size/dimension tokens (e.g. KECIL, BESAR, SIZE_S..SIZE_XXL, PANJANG, PENDEK).
     *
     * @return string[]
     */
    public function extractQualitativeSizes(string $normalizedName): array
    {
        $map = [
            'K' => 'KECIL',
            'KECIL' => 'KECIL',
            'SMALL' => 'KECIL',
            'MINI' => 'KECIL',
            'B' => 'BESAR',
            'BESAR' => 'BESAR',
            'BIG' => 'BESAR',
            'LARGE' => 'BESAR',
            'SEDANG' => 'SEDANG',
            'MEDIUM' => 'SEDANG',
            'MED' => 'SEDANG',
            'JUMBO' => 'JUMBO',
            'TANGGUNG' => 'TANGGUNG',
            'TNG' => 'TANGGUNG',
            'SS' => 'SIZE_SS',
            'XS' => 'SIZE_XS',
            'S' => 'SIZE_S',
            'M' => 'SIZE_M',
            'L' => 'SIZE_L',
            'XL' => 'SIZE_XL',
            'XXL' => 'SIZE_XXL',
            'XXXL' => 'SIZE_XXXL',
            '2L' => 'SIZE_2L',
            '3L' => 'SIZE_3L',
            '4L' => 'SIZE_4L',
            '5L' => 'SIZE_5L',
            'PJG' => 'PANJANG',
            'PJ' => 'PANJANG',
            'PANJANG' => 'PANJANG',
            'PDK' => 'PENDEK',
            'PENDEK' => 'PENDEK',
            'PD' => 'PENDEK',
        ];

        $found = [];
        foreach (explode(' ', $normalizedName) as $tok) {
            if (isset($map[$tok])) {
                $found[] = $map[$tok];
            }
        }

        return array_values(array_unique($found));
    }

    /**
     * Extract canonical flavor/variant tokens so distinct flavors (e.g. ARBEIN vs NANAS) are not merged.
     *
     * @return string[]
     */
    public function extractFlavors(string $normalizedName): array
    {
        $map = [
            'COKLAT' => 'COKLAT',
            'STRAWBERRY' => 'STRAWBERRY',
            'ARBEIN' => 'ARBEIN',
            'NANAS' => 'NANAS',
            'PINEAPPLE' => 'NANAS',
            'CHERRY' => 'CHERRY',
            'BLUEBERRY' => 'BLUEBERRY',
            'LOBI' => 'LOBI',
            'DURIAN' => 'DURIAN',
            'VANILLA' => 'VANILLA',
            'CHEESE' => 'CHEESE',
            'KEJU' => 'CHEESE',
            'MELON' => 'MELON',
            'JERUK' => 'ORANGE',
            'ORANGE' => 'ORANGE',
            'ANGGUR' => 'GRAPE',
            'GRAPE' => 'GRAPE',
            'APEL' => 'APPLE',
            'APPLE' => 'APPLE',
            'MANGGA' => 'MANGO',
            'MANGO' => 'MANGO',
            'PANDAN' => 'PANDAN',
            'MOCCA' => 'MOCCA',
            'MOKA' => 'MOCCA',
            'KOPI' => 'COFFEE',
            'COFFEE' => 'COFFEE',
            'MATCHA' => 'MATCHA',
            'GREENTEA' => 'MATCHA',
            'CARAMEL' => 'CARAMEL',
            'KARAMEL' => 'CARAMEL',
            'LYCHEE' => 'LYCHEE',
            'LECI' => 'LYCHEE',
            'LEMON' => 'LEMON',
            'LIME' => 'LIME',
            'MINT' => 'MINT',
            'MADU' => 'HONEY',
            'HONEY' => 'HONEY',
            'KACANG' => 'PEANUT',
            'PEANUT' => 'PEANUT',
            'KELAPA' => 'COCONUT',
            'COCONUT' => 'COCONUT',
            'PISANG' => 'BANANA',
            'BANANA' => 'BANANA',
            'TARO' => 'TARO',
            'TIRAMISU' => 'TIRAMISU',
            'REDVELVET' => 'REDVELVET',
            'SKINCARE' => 'SKINCARE',
            'CAPPUCCINO' => 'CAPPUCCINO',
            'HAZELNUT' => 'HAZELNUT',
            'ALMOND' => 'ALMOND',
            'AVOCADO' => 'AVOCADO',
            'ALPUKAT' => 'AVOCADO',
            'JAMBU' => 'GUAVA',
            'GUAVA' => 'GUAVA',
            'SIRSAK' => 'SOURSOP',
            'MARKISA' => 'PASSIONFRUIT',
            'BLACKCURRANT' => 'BLACKCURRANT',
            'ORIGINAL' => 'ORIGINAL',
            'PEDAS' => 'PEDAS',
            'SPICY' => 'PEDAS',
            'BALADO' => 'BALADO',
            'BBQ' => 'BBQ',
            'BARBEQUE' => 'BBQ',
            'SAPI' => 'BEEF',
            'BEEF' => 'BEEF',
            'AYAM' => 'CHICKEN',
            'CHICKEN' => 'CHICKEN',
            'UDANG' => 'SHRIMP',
            'SHRIMP' => 'SHRIMP',
            'SOTO' => 'SOTO',
            'RENDANG' => 'RENDANG',
            'KARI' => 'CURRY',
            'CURRY' => 'CURRY',
            'JAGUNG' => 'CORN',
            'CORN' => 'CORN',
            'BAWANG' => 'BAWANG',
            'GORENG' => 'GORENG',
            'BAKAR' => 'BAKAR',
            'PANGGANG' => 'PANGGANG',
            'GULAI' => 'GULAI',
            'RAWON' => 'RAWON',
            'BAKSO' => 'BAKSO',
            'BASO' => 'BAKSO',
        ];

        $found = [];
        foreach (explode(' ', $normalizedName) as $tok) {
            if (isset($map[$tok])) {
                $found[] = $map[$tok];
            }
        }

        return array_values(array_unique($found));
    }

    /**
     * Extract strict unit/pack counts (e.g. "4OZ", "ISI 3") that must match exactly and never be shrinkflated.
     *
     * @return string[]
     */
    public function extractStrictCounts(string $normalizedName): array
    {
        $counts = [];
        if (preg_match_all('/\b(\d+(?:\.\d+)?)\s*OZ\b/', $normalizedName, $m)) {
            foreach ($m[1] as $val) {
                $counts[] = 'OZ:' . $val;
            }
        }
        if (preg_match_all('/\bISI\s+(\d+)\b/', $normalizedName, $m)) {
            foreach ($m[1] as $val) {
                $counts[] = 'ISI:' . $val;
            }
        }
        return array_values(array_unique($counts));
    }

    /**
     * Extract canonical color/finish variant tokens (e.g. WRN, HITAM, PUTIH, SILVER).
     *
     * @return string[]
     */
    public function extractColors(string $normalizedName): array
    {
        $map = [
            'WRN' => 'WRN',
            'WARNA' => 'WRN',
            'COLOR' => 'WRN',
            'HITAM' => 'HITAM',
            'BLACK' => 'HITAM',
            'PUTIH' => 'PUTIH',
            'WHITE' => 'PUTIH',
            'MERAH' => 'MERAH',
            'RED' => 'MERAH',
            'BIRU' => 'BIRU',
            'BLUE' => 'BIRU',
            'HIJAU' => 'HIJAU',
            'GREEN' => 'HIJAU',
            'KUNING' => 'KUNING',
            'YELLOW' => 'KUNING',
            'SILVER' => 'SILVER',
            'GOLD' => 'GOLD',
            'PINK' => 'PINK',
            'UNGU' => 'UNGU',
            'PURPLE' => 'UNGU',
            'VIOLET' => 'UNGU',
            'ABU' => 'ABU',
            'GREY' => 'ABU',
            'GRAY' => 'ABU',
        ];

        $found = [];
        foreach (explode(' ', $normalizedName) as $tok) {
            if (isset($map[$tok])) {
                $found[] = $map[$tok];
            }
        }

        return array_values(array_unique($found));
    }

    /**
     * Extract small standalone integer numbers (1..49, e.g. "CORONG PLS 9" vs "12", "NO 3" vs "4").
     *
     * @return int[]
     */
    public function extractSmallNumbers(string $normalizedName): array
    {
        $nums = [];
        foreach (explode(' ', $normalizedName) as $tok) {
            if (ctype_digit($tok)) {
                $val = (int) $tok;
                if ($val >= 1 && $val <= 49) {
                    $nums[] = $val;
                }
            }
        }
        return array_values(array_unique($nums));
    }
}
