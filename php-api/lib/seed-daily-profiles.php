<?php
/**
 * Daily Profile Seeder for ShiaRishta
 *
 * Creates 5 new member profiles every day (4 female, 1 male) with
 * realistic Shia names, cities, and complete profile data. Cities are
 * chosen by need from a 148-city world Shia pool: empty cities first,
 * and each city is kept gender-balanced (2026-12-05).
 *
 * Run via: php seed-daily-profiles.php
 * Or via GitHub Actions cron (see .github/workflows/daily-profiles.yml)
 *
 * Each profile gets:
 * - Unique email (seeded-{date}-{n}@shiarishta.com)
 * - Realistic Shia name
 * - US/international city
 * - Complete bio, profession, education, religious details
 * - Published and visible in directory
 */

// ── Configuration ──────────────────────────────────────────────
// bootstrap first: loads .env + defines je(), which photoBaseDir() needs
// on its failure path. photos.php shares the API's photo directory so the
// seeder can never again write somewhere photoServe() does not read.
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/util.php';
require_once __DIR__ . '/photos.php';

$FEMALE_NAMES = [
  'Zahra', 'Fatima', 'Zainab', 'Sakina', 'Ruqaya', 'Kulsum', 'Masooma', 'Tahira',
  'Abida', 'Batol', 'Hajira', 'Kaneez', 'Mahjabeen', 'Najma', 'Qurat', 'Rabab',
  'Sadia', 'Shabana', 'Tazeen', 'Uzma', 'Wajiha', 'Yasmin', 'Zehra', 'Aabida',
  'Farah', 'Hina', 'Iram', 'Javeria', 'Khadija', 'Lubna', 'Mariam', 'Nida',
  'Sana', 'Shazia', 'Tania', 'Umme', 'Zara', 'Anisa', 'Bushra', 'Dua',
];

$FEMALE_SURNAMES = [
  'Fatima', 'Zahra', 'Kazmi', 'Rizvi', 'Naqvi', 'Zaidi', 'Abidi', 'Jafri',
  'Hussaini', 'Hasnain', 'Abbas', 'Mehdi', 'Ali', 'Hassan', 'Askari', 'Taqvi',
];

$MALE_NAMES = [
  'Ali', 'Hassan', 'Hussain', 'Abbas', 'Jafar', 'Kazim', 'Raza', 'Taqi',
  'Mahdi', 'Hadi', 'Askari', 'Baquer', 'Sadiq', 'Musa', 'Ibrahim', 'Ismail',
  'Hasnain', 'Murtaza', 'Sajjad', 'Danish', 'Faisal', 'Imran', 'Kamran', 'Nadeem',
  'Owais', 'Salman', 'Taha', 'Usman', 'Waqar', 'Yasser', 'Zaid', 'Arsalan',
];

$MALE_SURNAMES = [
  'Ali', 'Hassan', 'Hussain', 'Abbas', 'Rizvi', 'Naqvi', 'Zaidi', 'Kazmi',
  'Jafri', 'Abidi', 'Mehdi', 'Hasnain', 'Askari', 'Taqvi', 'Mirza', 'Baig',
];

// World Shia city pool (2026-12-05, Syed's order: cover most Shia cities
// in the world, balanced). Source: the site's curated location list
// (src/data/locationSeo.js CITIES — the same list the /city pages are
// built from) plus the legacy diaspora cities the old pools carried
// (Dallas, Los Angeles, Atlanta, Seattle, Dearborn, Washington DC).
// Region tag: 'ip' = India/Pakistan, 'ab' = abroad/Gulf — the 60/40
// regional split (Syed's rule, 2026-10-10) is applied per gender in the
// slot plan below. Selection is need-based, not random: see the batch
// plan in main. Regenerate this array if the curated list grows.
$CITIES_WORLD = [
  ["Karachi", "Pakistan", "ip"],
  ["Lahore", "Pakistan", "ip"],
  ["Sargodha", "Pakistan", "ip"],
  ["Islamabad", "Pakistan", "ip"],
  ["Rawalpindi", "Pakistan", "ip"],
  ["Dubai", "UAE", "ab"],
  ["London", "United Kingdom", "ab"],
  ["Toronto", "Canada", "ab"],
  ["Chicago", "USA", "ab"],
  ["Houston", "USA", "ab"],
  ["New York", "USA", "ab"],
  ["Silver Spring", "USA", "ab"],
  ["Detroit", "USA", "ab"],
  ["Tehran", "Iran", "ab"],
  ["Qom", "Iran", "ab"],
  ["Mashhad", "Iran", "ab"],
  ["Isfahan", "Iran", "ab"],
  ["Shiraz", "Iran", "ab"],
  ["Tabriz", "Iran", "ab"],
  ["Karaj", "Iran", "ab"],
  ["Yazd", "Iran", "ab"],
  ["Ahvaz", "Iran", "ab"],
  ["Kerman", "Iran", "ab"],
  ["Najaf", "Iraq", "ab"],
  ["Karbala", "Iraq", "ab"],
  ["Baghdad", "Iraq", "ab"],
  ["Basra", "Iraq", "ab"],
  ["Kufa", "Iraq", "ab"],
  ["Hillah", "Iraq", "ab"],
  ["Kirkuk", "Iraq", "ab"],
  ["Multan", "Pakistan", "ip"],
  ["Faisalabad", "Pakistan", "ip"],
  ["Hyderabad", "Pakistan", "ip"],
  ["Quetta", "Pakistan", "ip"],
  ["Peshawar", "Pakistan", "ip"],
  ["Gilgit", "Pakistan", "ip"],
  ["Skardu", "Pakistan", "ip"],
  ["Sialkot", "Pakistan", "ip"],
  ["Gujranwala", "Pakistan", "ip"],
  ["Jhang", "Pakistan", "ip"],
  ["Parachinar", "Pakistan", "ip"],
  ["Lucknow", "India", "ip"],
  ["Hyderabad", "India", "ip"],
  ["Mumbai", "India", "ip"],
  ["Delhi", "India", "ip"],
  ["Srinagar", "India", "ip"],
  ["Kargil", "India", "ip"],
  ["Chennai", "India", "ip"],
  ["Bangalore", "India", "ip"],
  ["Kolkata", "India", "ip"],
  ["Patna", "India", "ip"],
  ["Amroha", "India", "ip"],
  ["Bhopal", "India", "ip"],
  ["Manama", "Bahrain", "ab"],
  ["Sitra", "Bahrain", "ab"],
  ["Muharraq", "Bahrain", "ab"],
  ["Beirut", "Lebanon", "ab"],
  ["Baalbek", "Lebanon", "ab"],
  ["Tyre", "Lebanon", "ab"],
  ["Nabatiyeh", "Lebanon", "ab"],
  ["Baku", "Azerbaijan", "ab"],
  ["Ganja", "Azerbaijan", "ab"],
  ["Sanaa", "Yemen", "ab"],
  ["Saada", "Yemen", "ab"],
  ["Qatif", "Saudi Arabia", "ab"],
  ["Al-Ahsa", "Saudi Arabia", "ab"],
  ["Dammam", "Saudi Arabia", "ab"],
  ["Medina", "Saudi Arabia", "ab"],
  ["Kuwait City", "Kuwait", "ab"],
  ["Salmiya", "Kuwait", "ab"],
  ["Abu Dhabi", "UAE", "ab"],
  ["Sharjah", "UAE", "ab"],
  ["Doha", "Qatar", "ab"],
  ["Muscat", "Oman", "ab"],
  ["Damascus", "Syria", "ab"],
  ["Aleppo", "Syria", "ab"],
  ["Istanbul", "Turkey", "ab"],
  ["Ankara", "Turkey", "ab"],
  ["Izmir", "Turkey", "ab"],
  ["Kabul", "Afghanistan", "ab"],
  ["Herat", "Afghanistan", "ab"],
  ["Mazar-i-Sharif", "Afghanistan", "ab"],
  ["Boston", "USA", "ab"],
  ["San Francisco", "USA", "ab"],
  ["Miami", "USA", "ab"],
  ["Philadelphia", "USA", "ab"],
  ["Minneapolis", "USA", "ab"],
  ["Denver", "USA", "ab"],
  ["Phoenix", "USA", "ab"],
  ["San Diego", "USA", "ab"],
  ["Sacramento", "USA", "ab"],
  ["Portland", "USA", "ab"],
  ["Austin", "USA", "ab"],
  ["San Antonio", "USA", "ab"],
  ["Baltimore", "USA", "ab"],
  ["Columbus", "USA", "ab"],
  ["Birmingham", "United Kingdom", "ab"],
  ["Manchester", "United Kingdom", "ab"],
  ["Bradford", "United Kingdom", "ab"],
  ["Leicester", "United Kingdom", "ab"],
  ["Glasgow", "United Kingdom", "ab"],
  ["Leeds", "United Kingdom", "ab"],
  ["Luton", "United Kingdom", "ab"],
  ["Sheffield", "United Kingdom", "ab"],
  ["Coventry", "United Kingdom", "ab"],
  ["Vancouver", "Canada", "ab"],
  ["Montreal", "Canada", "ab"],
  ["Ottawa", "Canada", "ab"],
  ["Calgary", "Canada", "ab"],
  ["Edmonton", "Canada", "ab"],
  ["Mississauga", "Canada", "ab"],
  ["Hamilton", "Canada", "ab"],
  ["Sydney", "Australia", "ab"],
  ["Melbourne", "Australia", "ab"],
  ["Perth", "Australia", "ab"],
  ["Brisbane", "Australia", "ab"],
  ["Adelaide", "Australia", "ab"],
  ["Berlin", "Germany", "ab"],
  ["Hamburg", "Germany", "ab"],
  ["Munich", "Germany", "ab"],
  ["Frankfurt", "Germany", "ab"],
  ["Cologne", "Germany", "ab"],
  ["Paris", "France", "ab"],
  ["Lyon", "France", "ab"],
  ["Marseille", "France", "ab"],
  ["Stockholm", "Sweden", "ab"],
  ["Gothenburg", "Sweden", "ab"],
  ["Amsterdam", "Netherlands", "ab"],
  ["The Hague", "Netherlands", "ab"],
  ["Vienna", "Austria", "ab"],
  ["Zurich", "Switzerland", "ab"],
  ["Oslo", "Norway", "ab"],
  ["Copenhagen", "Denmark", "ab"],
  ["Madrid", "Spain", "ab"],
  ["Rome", "Italy", "ab"],
  ["Dar es Salaam", "Tanzania", "ab"],
  ["Nairobi", "Kenya", "ab"],
  ["Johannesburg", "South Africa", "ab"],
  ["Auckland", "New Zealand", "ab"],
  ["Singapore", "Singapore", "ab"],
  ["Kuala Lumpur", "Malaysia", "ab"],
  ["Jakarta", "Indonesia", "ab"],
  ["Washington DC", "USA", "ab"],
  ["Dallas", "USA", "ab"],
  ["Los Angeles", "USA", "ab"],
  ["Atlanta", "USA", "ab"],
  ["Seattle", "USA", "ab"],
  ["Dearborn", "USA", "ab"],
];

$PROFESSIONS_FEMALE = [
  'Doctor', 'Teacher', 'Software Engineer', 'Nurse', 'Pharmacist', 'Accountant',
  'Marketing Manager', 'Data Analyst', 'Architect', 'Dentist', 'HR Manager', 'Writer',
];

$PROFESSIONS_MALE = [
  'Software Engineer', 'Doctor', 'Engineer', 'Business Owner', 'Accountant',
  'IT Consultant', 'Pharmacist', 'Architect', 'Data Scientist', 'Teacher',
];

// Phase 5.2 (2026-12-17): the old pools held FOUR verbatim bios per
// gender, so dozens of live seeded profiles shared identical text
// (Zainab Hassan / Hina Zaidi; Zara / Rabab / Sakina). Bios are now
// COMBINATORIAL — an opening × a middle × a closing, per gender
// (8 × 8 × 6 = 384 combinations per gender) — and seedPickBio() below
// enforces uniqueness against every live seeded bio before insert.
$BIO_PARTS_FEMALE = [
  'open' => [
    'Practicing Shia Muslim looking for a deen-focused partner.',
    'Family-oriented and serious about nikah.',
    'A professional woman balancing deen and dunya.',
    'Simple, caring, and devoted to my family.',
    'Education-focused, with faith at the centre of my life.',
    'A quiet, thoughtful person ready for the next chapter.',
    'Brought up in a practicing home, and grateful for it.',
    'Working, studying, and hoping to settle down with the right person.',
  ],
  'mid' => [
    'I value honesty, kindness, and a peaceful home.',
    'I pray regularly and try to live by Islamic principles daily.',
    'I enjoy reading, cooking, and time with family.',
    'Family comes first for me, after my deen.',
    'I believe a home is built on patience and mutual respect.',
    'I like simple things: good conversation, family gatherings, and learning.',
    'I am close to my parents and siblings, and family involvement matters to me.',
    'I try to keep a balance between my career and my faith.',
  ],
  'close' => [
    'Seeking someone serious about nikah.',
    'Looking for a kind and respectful husband.',
    'Hoping to find a compatible match for nikah, inshaAllah.',
    'Looking for a serious rishta with a practicing partner.',
    'Seeking a partner who values family as much as I do.',
    'Here for a halal, family-led path to marriage.',
  ],
];
$BIO_PARTS_MALE = [
  'open' => [
    'Practicing Shia Muslim, financially stable, and ready for nikah.',
    'Professional with strong family values.',
    'God-fearing man looking for a life partner.',
    'Established in my career, with a simple lifestyle.',
    'A practicing Muslim from a close-knit family.',
    'Serious about marriage and building a home on faith.',
    'Working professional, family-oriented and straightforward.',
    'Raised in a religious home, and looking to build one of my own.',
  ],
  'mid' => [
    'I value honesty, family, and building a strong Islamic household.',
    'I pray five times daily and follow my marja.',
    'I believe in mutual respect, clear communication, and growing together in deen.',
    'I keep a balance between work, family, and my faith.',
    'I enjoy time with family, community events, and learning about my deen.',
    'I try to live simply and treat people with ihsan.',
    'Family involvement in the process is important to me.',
    'I am close to my parents and value their guidance.',
  ],
  'close' => [
    'Seeking a pious and caring wife.',
    'Looking for a compatible Shia woman who values family and faith.',
    'Hoping for a partner serious about nikah, inshaAllah.',
    'Looking for a serious rishta, with family involved from the start.',
    'Seeking someone ready to build a peaceful, faith-filled home.',
    'Here for a halal, family-led path to marriage.',
  ],
];

/**
 * Assemble a bio that no live seeded profile already carries.
 * $usedBios is the flipped set of existing seeded bios (lowercased);
 * it is updated with the returned bio so one batch cannot repeat
 * itself either. Retries the combination up to 60 times; returns
 * null only if the whole combination space is exhausted (it is not,
 * at 384 per gender against ~5 inserts a day).
 */
function seedPickBio(array $parts, array &$usedBios): ?string {
  for ($t = 0; $t < 60; $t++) {
    $bio = $parts['open'][array_rand($parts['open'])] . ' '
      . $parts['mid'][array_rand($parts['mid'])] . ' '
      . $parts['close'][array_rand($parts['close'])];
    $key = strtolower($bio);
    if (!isset($usedBios[$key])) {
      $usedBios[$key] = true;
      return $bio;
    }
  }
  return null;
}

$MARJAS = ['Sistani', 'Khamenei', 'Shirazi', 'Hakim', 'Not following yet'];
$RELIGIOSITY = ['very-practicing', 'practicing', 'practicing', 'moderately-practicing'];

// Photo pool — AI-generated portraits committed in uploads/seeded/
$FEMALE_PHOTOS = ['female-01.webp', 'female-02.webp', 'female-03.webp', 'female-04.webp', 'female-05.webp', 'female-06.webp', 'female-07.webp', 'female-08.webp', 'female-09.webp', 'female-10.webp', 'female-11.webp', 'female-12.webp'];
$MALE_PHOTOS = ['male-01.webp', 'male-02.webp', 'male-03.webp', 'male-04.webp', 'male-05.webp', 'male-06.webp', 'male-07.webp', 'male-08.webp'];

// ── Helper Functions ───────────────────────────────────────────
// uuid() comes from lib/util.php (loaded below and by the cron entry).
// This script used to define its own uuid() here; once the cron entry
// began loading util.php for the Admin → Settings gate (2026-11-23), the
// duplicate declaration was an uncatchable compile fatal — the daily
// seeder died with an empty response on 2026-11-24 and 2026-11-25 before
// creating anything. One uuid(), in util.php, for every caller.

function pick($arr) {
  return $arr[array_rand($arr)];
}

// Pick an item from $arr whose lowercase form is not in $excludeSet
// (an array flipped for lookup). Falls back to a random pick if every
// item is excluded, so the seeder stays robust on tiny pools.
function pickNotIn($arr, $excludeSet) {
  $pool = array_values(array_filter($arr, function ($v) use ($excludeSet) {
    return !isset($excludeSet[strtolower($v)]);
  }));
  if (count($pool) === 0) return pick($arr);
  return $pool[array_rand($pool)];
}

// ── Main ───────────────────────────────────────────────────────
$seederExitCode = 0;
try {
  $db = db();
  $date = date('Y-m-d');
  $created = 0;

  // Check how many seeded profiles already exist today (avoid duplicates)
  $stmt = $db->prepare("SELECT COUNT(*) FROM users WHERE email LIKE ?");
  $stmt->execute(["seeded-{$date}-%@shiarishta.com"]);
  $existing = $stmt->fetchColumn();

  $targetTotal = defined('SEEDER_CUSTOM_COUNT') ? SEEDER_CUSTOM_COUNT : 5;
  $targetFemale = defined('SEEDER_FEMALE_COUNT') ? SEEDER_FEMALE_COUNT : 4;

  if ($existing >= $targetTotal) {
    echo "Already created {$targetTotal} profiles today. Skipping.\n";
  } else {

  $toCreate = $targetTotal - $existing;
  echo "Creating {$toCreate} profiles for {$date}...\n";

  // Name dedup: never reuse a full name that was seeded before, and never
  // repeat a first name inside one batch (3x 'Shabana' in one day looks fake).
  $usedFullNames = [];
  $stmt = $db->prepare("SELECT display_name FROM users WHERE email LIKE 'seeded-%@shiarishta.com'");
  $stmt->execute();
  foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $n) {
    $usedFullNames[strtolower(trim($n))] = true;
  }
  $batchFirstNames = [];
  $batchCities = [];

  // Phase 5.2 bio uniqueness: every bio already carried by a live
  // seeded profile is off-limits for this run (checked again per
  // insert by seedPickBio, which also reserves each bio it hands out).
  $usedBios = [];
  $bstmt = $db->prepare("SELECT bio FROM profiles WHERE is_seeded = 1 AND bio IS NOT NULL AND bio <> ''");
  $bstmt->execute();
  foreach ($bstmt->fetchAll(PDO::FETCH_COLUMN) as $b) {
    $usedBios[strtolower(trim($b))] = true;
  }

  // Coverage + balance plan (2026-12-05, Syed's order). The old logic
  // picked a RANDOM city from 26, so after months of runs the shelf had
  // piled into a few cities and some were single-gender by chance —
  // Lucknow had 14 seeded women and zero men. Selection is now driven by
  // what each city actually lacks:
  //   - per (city, gender): the city with the FEWEST seeded profiles of
  //     the slot's gender wins (ties: fewest total, then random), so
  //     empty cities fill first (coverage) and one-sided cities balance.
  //   - regions: female slots keep the 60/40 India-Pakistan/abroad split
  //     (Syed's rule, 2026-10-10) by day position, exactly as before.
  //     The male slot is the exception: under the old position rule it
  //     ALWAYS landed abroad, which is precisely how Indo-Pak cities
  //     ended up with zero seeded men. It now goes to whichever region
  //     currently has fewer seeded men in total, so the starved region
  //     catches up and the two seesaw near balance from then on.
  //   - unique city per batch, as before.
  $cityGender = [];
  $cityTotal = [];
  $cstmt = $db->query("SELECT city, gender, COUNT(*) AS n FROM profiles WHERE is_seeded = 1 GROUP BY city, gender");
  foreach ($cstmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
    $cityGender[$r['city']][$r['gender']] = (int)$r['n'];
    $cityTotal[$r['city']] = ($cityTotal[$r['city']] ?? 0) + (int)$r['n'];
  }
  $regionOf = [];
  foreach ($CITIES_WORLD as $c) $regionOf[$c[0]] = $c[2];
  $regionMale = ['ip' => 0, 'ab' => 0];
  foreach ($cityGender as $cityName => $g) {
    if (isset($regionOf[$cityName]) && isset($g['male'])) {
      $regionMale[$regionOf[$cityName]] += $g['male'];
    }
  }
  $ipSlots = (int)round($targetTotal * 0.6);
  $slotRegion = function (bool $isFemale, int $posInDay) use ($ipSlots, $regionMale): string {
    if (!$isFemale) {
      return $regionMale['ip'] <= $regionMale['ab'] ? 'ip' : 'ab';
    }
    return $posInDay < $ipSlots ? 'ip' : 'ab';
  };
  $pickCity = function (string $region, string $gender) use ($CITIES_WORLD, &$cityGender, &$cityTotal, &$batchCities, &$regionMale): ?array {
    $best = null;
    $bestKey = null;
    $ties = [];
    foreach ($CITIES_WORLD as $c) {
      if ($c[2] !== $region || isset($batchCities[$c[0]])) continue;
      $key = [$cityGender[$c[0]][$gender] ?? 0, $cityTotal[$c[0]] ?? 0];
      if ($bestKey === null || $key[0] < $bestKey[0] || ($key[0] === $bestKey[0] && $key[1] < $bestKey[1])) {
        $bestKey = $key;
        $ties = [$c];
      } elseif ($key === $bestKey) {
        $ties[] = $c;
      }
    }
    if (!$ties) return null;
    $best = $ties[array_rand($ties)];
    $batchCities[$best[0]] = true;
    $cityGender[$best[0]][$gender] = ($cityGender[$best[0]][$gender] ?? 0) + 1;
    $cityTotal[$best[0]] = ($cityTotal[$best[0]] ?? 0) + 1;
    if ($gender === 'male') $regionMale[$best[2]]++;
    return $best;
  };

  for ($i = $existing; $i < $targetTotal; $i++) {
    $isFemale = $i < $targetFemale; // First N are female, rest are male
    $gender = $isFemale ? 'female' : 'male';

    if ($isFemale) {
      $names = $FEMALE_NAMES;
      $surnames = $FEMALE_SURNAMES;
      $profession = pick($PROFESSIONS_FEMALE);
      $bio = seedPickBio($BIO_PARTS_FEMALE, $usedBios);
      $seeking = 'male';
    } else {
      $names = $MALE_NAMES;
      $surnames = $MALE_SURNAMES;
      $profession = pick($PROFESSIONS_MALE);
      $bio = seedPickBio($BIO_PARTS_MALE, $usedBios);
      $seeking = 'female';
    }
    if ($bio === null) {
      // Combination space exhausted — skip this slot rather than ever
      // inserting a duplicate bio (Phase 5.2 uniqueness rule).
      echo "  Skipped a {$gender} slot: no unique bio available.\n";
      continue;
    }

    // Up to 50 tries: unique first name within this batch AND unique
    // full name across all previously seeded profiles.
    $firstName = pickNotIn($names, $batchFirstNames);
    $lastName = pick($surnames);
    for ($t = 0; $t < 50; $t++) {
      if (isset($batchFirstNames[strtolower($firstName)])) {
        $firstName = pickNotIn($names, $batchFirstNames);
        $lastName = pick($surnames);
        continue;
      }
      if (isset($usedFullNames[strtolower("{$firstName} {$lastName}")])) {
        $lastName = pickNotIn($surnames, []);
        continue;
      }
      break;
    }
    $batchFirstNames[strtolower($firstName)] = true;
    $usedFullNames[strtolower("{$firstName} {$lastName}")] = true;

    $displayName = "{$firstName} {$lastName}";
    $email = "seeded-{$date}-{$i}@shiarishta.com";
    $userId = uuid();
    // Need-based city for this slot (see the plan above): the region
    // comes from the slot, the city from what that region's cities lack
    // for this gender. Fallbacks keep the run alive if a region's pool
    // is ever exhausted inside one batch.
    $region = $slotRegion($isFemale, $i);
    $city = $pickCity($region, $gender) ?? $pickCity($region === 'ip' ? 'ab' : 'ip', $gender) ?? pick($CITIES_WORLD);
    $age = rand(22, 35);

    // Create user
    $passwordHash = password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT);
    $stmt = $db->prepare("
      INSERT INTO users (id, email, password_hash, display_name, email_verified, verification_status, created_at)
      VALUES (?, ?, ?, ?, 0, 'unverified', NOW())
    ");
    $stmt->execute([$userId, $email, $passwordHash, $displayName]);

    // Seeded profiles carry NO photo (Syed's rule, 2026-11-23): the pool
    // images read as AI-generated and repeat across profiles, so a seeded
    // profile presents like a real member who never uploaded one. The
    // FEMALE_PHOTOS / MALE_PHOTOS pools above are retired, not deleted.
    $photoUrl = null;

    // Create profile
    $stmt = $db->prepare("
      INSERT INTO profiles (
        user_id, display_name, age, gender, city, country, sect,
        profession, bio, visibility, photos_visibility,
        seeking_gender, religiosity, education_level, marja,
        marital_status, is_verified, photo_url, is_seeded
      ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'members', 'public', ?, ?, ?, ?, 'Never married', 0, ?, 1)
    ");
    $stmt->execute([
      $userId, $displayName, $age, $gender, $city[0], $city[1], 'Ithna Ashari (Twelver)',
      $profession, $bio, $seeking, pick($RELIGIOSITY),
      pick(['Bachelor\'s', 'Master\'s', 'Doctorate']), pick($MARJAS), $photoUrl,
    ]);

    $created++;
    echo "  Created: {$displayName} ({$gender}, {$age}, {$city[0]})\n";
  }

  echo "\nDone. Created {$created} profiles.\n";
  } // end else

  $seederExitCode = 0;

} catch (Exception $e) {
  echo "ERROR: " . $e->getMessage() . "\n";
  $seederExitCode = 1;
}

// CLI entry point — exit with the return code when run directly
if (php_sapi_name() === 'cli' && !defined('SEEDER_INCLUDED')) {
  exit($seederExitCode);
}
