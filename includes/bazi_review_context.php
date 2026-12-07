<?php
/**
 * Deterministic BaZi context for review reports.
 *
 * The calculations here provide verified pillars, ten-god labels and branch
 * relationships to the LLM. Interpretation remains a traditional-cultural
 * perspective and must never override the user's recorded facts.
 */

function bazi_mod(int $value, int $modulus): int {
    return (($value % $modulus) + $modulus) % $modulus;
}

function bazi_stems(): array {
    return ['甲','乙','丙','丁','戊','己','庚','辛','壬','癸'];
}

function bazi_branches(): array {
    return ['子','丑','寅','卯','辰','巳','午','未','申','酉','戌','亥'];
}

function bazi_sexagenary(int $index): string {
    $stems = bazi_stems();
    $branches = bazi_branches();
    return $stems[bazi_mod($index, 10)] . $branches[bazi_mod($index, 12)];
}

function bazi_valid_pillar(?string $pillar): bool {
    return preg_match('/^[甲乙丙丁戊己庚辛壬癸][子丑寅卯辰巳午未申酉戌亥]$/u', (string)$pillar) === 1;
}

function bazi_year_pillar(string $date): string {
    $point = new DateTimeImmutable($date);
    $year = (int)$point->format('Y');
    // Classical year division uses Li Chun. The app uses the common Feb 4
    // boundary; dates close to the boundary must be treated as approximate.
    if ($point->format('m-d') < '02-04') $year--;
    return bazi_sexagenary($year - 1984); // 1984 is 甲子.
}

function bazi_solar_month_offset(string $date): int {
    $md = (new DateTimeImmutable($date))->format('m-d');
    if ($md >= '12-07' || $md < '01-06') return 10; // 子
    if ($md >= '11-07') return 9;  // 亥
    if ($md >= '10-08') return 8;  // 戌
    if ($md >= '09-08') return 7;  // 酉
    if ($md >= '08-08') return 6;  // 申
    if ($md >= '07-07') return 5;  // 未
    if ($md >= '06-06') return 4;  // 午
    if ($md >= '05-06') return 3;  // 巳
    if ($md >= '04-05') return 2;  // 辰
    if ($md >= '03-06') return 1;  // 卯
    if ($md >= '02-04') return 0;  // 寅
    return 11;                     // 丑
}

function bazi_month_pillar(string $date): string {
    $yearPillar = bazi_year_pillar($date);
    $yearStem = mb_substr($yearPillar, 0, 1, 'UTF-8');
    $startStem = [
        '甲' => 2, '己' => 2, // 丙寅
        '乙' => 4, '庚' => 4, // 戊寅
        '丙' => 6, '辛' => 6, // 庚寅
        '丁' => 8, '壬' => 8, // 壬寅
        '戊' => 0, '癸' => 0, // 甲寅
    ][$yearStem];
    $offset = bazi_solar_month_offset($date);
    $stems = bazi_stems();
    $branches = bazi_branches();
    return $stems[($startStem + $offset) % 10] . $branches[(2 + $offset) % 12];
}

function bazi_day_pillar(string $date): string {
    // 2000-01-07 is a verified 甲子 day; the sexagenary day advances daily.
    $base = new DateTimeImmutable('2000-01-07');
    $point = new DateTimeImmutable($date);
    $days = (int)$base->diff($point)->format('%r%a');
    return bazi_sexagenary($days);
}

function bazi_stem_meta(string $stem): ?array {
    $meta = [
        '甲' => ['element' => '木', 'yin' => false], '乙' => ['element' => '木', 'yin' => true],
        '丙' => ['element' => '火', 'yin' => false], '丁' => ['element' => '火', 'yin' => true],
        '戊' => ['element' => '土', 'yin' => false], '己' => ['element' => '土', 'yin' => true],
        '庚' => ['element' => '金', 'yin' => false], '辛' => ['element' => '金', 'yin' => true],
        '壬' => ['element' => '水', 'yin' => false], '癸' => ['element' => '水', 'yin' => true],
    ];
    return $meta[$stem] ?? null;
}

function bazi_ten_god(string $dayMaster, string $targetStem): string {
    $day = bazi_stem_meta($dayMaster);
    $target = bazi_stem_meta($targetStem);
    if (!$day || !$target) return '';
    $samePolarity = $day['yin'] === $target['yin'];
    $generates = ['木'=>'火','火'=>'土','土'=>'金','金'=>'水','水'=>'木'];
    $controls = ['木'=>'土','土'=>'水','水'=>'火','火'=>'金','金'=>'木'];
    if ($day['element'] === $target['element']) return $samePolarity ? '比肩' : '劫财';
    if ($generates[$day['element']] === $target['element']) return $samePolarity ? '食神' : '伤官';
    if ($generates[$target['element']] === $day['element']) return $samePolarity ? '偏印' : '正印';
    if ($controls[$day['element']] === $target['element']) return $samePolarity ? '偏财' : '正财';
    if ($controls[$target['element']] === $day['element']) return $samePolarity ? '七杀' : '正官';
    return '';
}

function bazi_hidden_stems(string $branch): array {
    return [
        '子'=>['癸'], '丑'=>['己','癸','辛'], '寅'=>['甲','丙','戊'], '卯'=>['乙'],
        '辰'=>['戊','乙','癸'], '巳'=>['丙','庚','戊'], '午'=>['丁','己'], '未'=>['己','丁','乙'],
        '申'=>['庚','壬','戊'], '酉'=>['辛'], '戌'=>['戊','辛','丁'], '亥'=>['壬','甲'],
    ][$branch] ?? [];
}

function bazi_pair_matches(string $a, string $b, array $pairs): bool {
    foreach ($pairs as $pair) {
        if (($a === $pair[0] && $b === $pair[1]) || ($a === $pair[1] && $b === $pair[0])) return true;
    }
    return false;
}

function bazi_branch_relations(string $branch, array $natalBranches): array {
    $relations = [];
    $pairRules = [
        '六冲' => [['子','午'],['丑','未'],['寅','申'],['卯','酉'],['辰','戌'],['巳','亥']],
        '六合' => [['子','丑'],['寅','亥'],['卯','戌'],['辰','酉'],['巳','申'],['午','未']],
        '相害' => [['子','未'],['丑','午'],['寅','巳'],['卯','辰'],['申','亥'],['酉','戌']],
        '相刑' => [['子','卯'],['寅','巳'],['巳','申'],['寅','申'],['丑','戌'],['戌','未'],['丑','未']],
    ];
    foreach ($natalBranches as $natal) {
        foreach ($pairRules as $label => $pairs) {
            if (bazi_pair_matches($branch, $natal, $pairs)) $relations[] = $branch . $natal . $label;
        }
        if ($branch === $natal && in_array($branch, ['辰','午','酉','亥'], true)) $relations[] = $branch . $branch . '自刑';
    }
    return array_values(array_unique($relations));
}

function bazi_group_relations(array $natalBranches, array $temporalBranches): array {
    $all = array_values(array_unique(array_merge($natalBranches, $temporalBranches)));
    $groups = [
        '申子辰三合水局' => ['申','子','辰'], '亥卯未三合木局' => ['亥','卯','未'],
        '寅午戌三合火局' => ['寅','午','戌'], '巳酉丑三合金局' => ['巳','酉','丑'],
        '寅卯辰三会木局' => ['寅','卯','辰'], '巳午未三会火局' => ['巳','午','未'],
        '申酉戌三会金局' => ['申','酉','戌'], '亥子丑三会水局' => ['亥','子','丑'],
    ];
    $matches = [];
    foreach ($groups as $label => $members) {
        if (!array_diff($members, $all) && array_intersect($members, $temporalBranches)) $matches[] = $label;
    }
    return $matches;
}

function bazi_pillar_detail(string $pillar, string $dayMaster, array $natalBranches = []): array {
    $stem = mb_substr($pillar, 0, 1, 'UTF-8');
    $branch = mb_substr($pillar, 1, 1, 'UTF-8');
    $hidden = bazi_hidden_stems($branch);
    return [
        'pillar' => $pillar,
        'stem_ten_god' => bazi_ten_god($dayMaster, $stem),
        'hidden_stems' => $hidden,
        'hidden_ten_gods' => array_map(fn($item) => bazi_ten_god($dayMaster, $item), $hidden),
        'natal_relations' => $natalBranches ? bazi_branch_relations($branch, $natalBranches) : [],
    ];
}

function build_bazi_review_context(PDO $db, array $stats): array {
    $profile = $db->query('SELECT * FROM user_profile WHERE id = 1')->fetch() ?: [];
    $pillars = [
        'year' => (string)($profile['bazi_year'] ?? ''),
        'month' => (string)($profile['bazi_month'] ?? ''),
        'day' => (string)($profile['bazi_day'] ?? ''),
        'time' => (string)($profile['bazi_time'] ?? ''),
    ];
    if (count(array_filter($pillars, 'bazi_valid_pillar')) < 4) {
        return [
            'available' => false,
            'message' => '个人侧写中的四柱信息不完整，请先填写年柱、月柱、日柱和时柱。',
        ];
    }

    $dayMaster = mb_substr($pillars['day'], 0, 1, 'UTF-8');
    $natalBranches = array_map(fn($pillar) => mb_substr($pillar, 1, 1, 'UTF-8'), array_values($pillars));
    $natalDetails = [];
    foreach ($pillars as $name => $pillar) $natalDetails[$name] = bazi_pillar_detail($pillar, $dayMaster);

    // For an in-progress natural week/month, use the latest observed day rather
    // than a future calendar boundary when calculating temporal context.
    $endDate = $stats['period']['data_end'] ?? $stats['period']['end'];
    $yearPillar = bazi_year_pillar($endDate);
    $monthPillar = bazi_month_pillar($endDate);
    $yearDetail = bazi_pillar_detail($yearPillar, $dayMaster, $natalBranches);
    $monthDetail = bazi_pillar_detail($monthPillar, $dayMaster, $natalBranches);
    $daily = [];
    foreach ($stats['daily'] as $day) {
        $pillar = bazi_day_pillar($day['date']);
        $detail = bazi_pillar_detail($pillar, $dayMaster, $natalBranches);
        $daily[] = ['date' => $day['date']] + $detail;
    }

    $temporalBranches = [
        mb_substr($yearPillar, 1, 1, 'UTF-8'),
        mb_substr($monthPillar, 1, 1, 'UTF-8'),
    ];

    return [
        'available' => true,
        'cultural_notice' => '四柱八字属于传统文化解释框架，不是科学预测，不能替代现实证据或重大决策判断。',
        'profile' => [
            'name' => (string)($profile['name'] ?? ''),
            'gender' => (string)($profile['gender'] ?? ''),
            'birth_date' => (string)($profile['birth_date'] ?? ''),
            'birth_time' => (string)($profile['birth_time'] ?? ''),
            'birth_place' => (string)($profile['birth_place'] ?? ''),
            'goals' => mb_substr((string)($profile['goals'] ?? ''), 0, 6000, 'UTF-8'),
        ],
        'natal' => [
            'pillars' => $pillars,
            'day_master' => $dayMaster,
            'details' => $natalDetails,
            'note' => '命局旺衰、格局和喜忌必须按 bazi-classical skill 综合月令、根气、透干和调候判断，不得仅凭五行数量下结论。',
        ],
        'period' => [
            'year' => $yearDetail,
            'month' => $monthDetail,
            'combined_relations' => bazi_group_relations($natalBranches, $temporalBranches),
            'daily' => $daily,
            'boundary_note' => '流年以立春、流月以节气为界；本程序使用常用节气日期边界，交界日前后需人工复核。',
        ],
    ];
}
