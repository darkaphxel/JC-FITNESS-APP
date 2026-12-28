<?php
// ============================================================
// JC Fitness demo seeder — review text + sentiment
//
// Review text is assembled from topic phrase banks (English and Taglish):
// an optional opener, one or two topic sentences, an optional closer. Every
// candidate is classified by the app's own sentiment engine (the local ML
// service behind includes/sentiment_functions.php) and only text whose label
// matches the star bucket is used: 4–5 → Positive, 3 → Neutral, 1–2 → Negative.
// Results are cached (cache/sentiment_cache.json) so re-runs are fast and
// identical.
// ============================================================

// ── Gym (weekly check-in) phrase banks ────────────────────────
// topic => [sentiment => [phrases]]. Topic keys map onto the gym category ratings.
const DR_GYM = [
    'equipment' => [
        'pos' => [
            'Complete ang equipment, hindi na kailangan maghintay ng matagal sa rack.',
            'The new dumbbells and cable machines are a big upgrade.',
            'Well-maintained equipment, smooth lahat ng machines.',
            'Love the variety of machines here, may Smith machine pa at leg press.',
            'Squat racks are always available at {am}, perfect for my schedule.',
            'All the treadmills worked fine this week, no broken units.',
            'The free weights section is well organized and everything is easy to find.',
            'Plates are always put back on the racks, ang ayos ng area.',
            'Great selection of barbells and the benches are sturdy.',
            'Really happy with the new {equip}.',
            'The {equip} they fixed last {day} works perfectly now.',
            'Ang smooth na ng {equip}, salamat sa pag-ayos!',
        ],
        'neg' => [
            'Sira na naman yung {equip}, ilang linggo na hindi inaayos.',
            'Several machines are broken and nobody seems to fix them.',
            'Kulang ang dumbbells, laging may naghahanap ng {dbkg}kg.',
            'The {equip} has been out of order for {n} weeks now.',
            'Some barbells are rusty and the grips are worn out.',
            'The {equip} makes a scary noise, I stopped using it.',
            'Only one squat rack works properly, super hassle.',
            'Broken bench pa rin sa free weights area, delikado.',
            'Yung {equip} may karatula na "out of order" since {day}.',
        ],
        'neu' => [
            'Some machines are old but they still work.',
            'Equipment is okay, though a few treadmills are slow.',
            'Medyo luma na yung ibang machines pero gumagana pa naman.',
            'Tried the {equip} this week.',
            'The {equip} was under maintenance on {day}.',
            'They moved the dumbbell rack near the mirrors.',
            'Used the {equip} for {mins} minutes on {day}.',
        ],
    ],
    'cleanliness' => [
        'pos' => [
            'Super clean ng gym, laging may naglilinis.',
            'The floors and benches are spotless every time I come in.',
            'Malinis yung CR and shower area, may sabon pa lagi.',
            'Staff wipe down the equipment regularly, very hygienic.',
            'Always smells fresh inside, I really appreciate it.',
            'Clean towels and sanitizer at every station. Love it.',
        ],
        'neg' => [
            'Ang dumi ng CR, walang tissue at walang sabon.',
            'Sweaty benches that nobody wipes, so gross.',
            'The floor near the free weights is dusty and sticky.',
            'Mabaho sa locker area, parang hindi nalilinisan.',
            'Trash bins were overflowing the whole week.',
            'The mats smell bad and the mirrors are dirty.',
        ],
        'neu' => [
            'Cleaning schedule seems to be in the afternoon.',
            'The CR was being cleaned when I arrived.',
            'Medyo maalikabok sa may stairs pero okay naman sa loob.',
            'They replaced the sanitizer bottles near the entrance.',
        ],
    ],
    'crowding' => [
        'pos' => [
            'Not crowded in the mornings, ang sarap mag-workout.',
            'Even at {pm} there was still space to train.',
            'Hindi siksikan this week, natapos ko agad ang routine ko.',
            'Easy to get a bench even after work. Great flow.',
            'Love the quiet hours late at night, parang sarili mong gym.',
            'Came in at {am} on {day} and had the squat rack all to myself.',
        ],
        'neg' => [
            'Sobrang siksikan pag {pm}, walang mabakanteng bench.',
            'Way too crowded after work hours, waited {mins} minutes for a rack.',
            'Ang daming tao, hindi ako makapag-workout ng maayos.',
            'Overcrowded every evening, people hogging machines with no time limit.',
            'Too many people in the cardio area, I gave up and went home.',
            'Waited {mins} minutes for the {equip} on {day}. Ridiculous.',
        ],
        'neu' => [
            'Usually busy around {pm}, mas maluwag pag umaga.',
            'The place gets busy after office hours.',
            'Moderate crowd this week, more people on weekends.',
            'Medyo crowded pag gabi pero manageable naman.',
            'I usually go around {am} before work.',
            'Came in on {day} and {day2} this week.',
        ],
    ],
    'aircon' => [
        'pos' => [
            'Malamig ang aircon kahit tanghali, ang comfortable.',
            'Good ventilation and the AC is strong even at peak hours.',
            'The new aircon units made a huge difference. So comfortable now.',
            'Cool and breezy inside, perfect for cardio.',
        ],
        'neg' => [
            'Ang init sa loob, parang walang aircon.',
            'The AC was broken the whole week. Unbearable.',
            'Mainit sa cardio area, tumutulo pawis kahit naglalalakad lang.',
            'So hot and humid inside, I felt dizzy after my workout.',
            'Aircon is too weak for this many people.',
        ],
        'neu' => [
            'Aircon could be a bit colder in the afternoon.',
            'Medyo mainit sa may treadmill area pero okay sa weights section.',
            'The fans near the entrance were turned off on Wednesday.',
        ],
    ],
    'staff' => [
        'pos' => [
            'Friendly ang front desk, laging nakangiti.',
            'Staff are approachable and helpful, they showed me how to use the leg press.',
            'Ate sa front desk is so accommodating.',
            'Kuya guard and the staff are super friendly.',
            'The staff remember my name, small thing but it means a lot.',
            'Quick check-in and the staff are always polite.',
        ],
        'neg' => [
            'Rude yung isang staff sa front desk.',
            'Nobody was at the desk when I needed help.',
            'Hindi approachable ang staff, parang ayaw tumulong.',
            'Staff were busy on their phones and ignored members.',
            'Unfriendly front desk, I felt unwelcome.',
        ],
        'neu' => [
            'New staff at the front desk this week.',
            'Front desk was closed during lunch, guard handled check-in.',
            'Staff announced a schedule change for cleaning.',
        ],
    ],
    'lockers' => [
        'pos' => [
            'Spacious ang locker room and secure.',
            'Lockers are clean and the showers have good water pressure.',
            'Love the new lockers, maluwag at may susi.',
            'Hot shower after a workout, sobrang sarap.',
        ],
        'neg' => [
            'Sira yung lock ng locker ko, hindi pa rin napapalitan.',
            'Walang tubig sa shower twice this week.',
            'Lockers are too small and some do not lock.',
            'The shower drains are clogged, nakakadiri.',
        ],
        'neu' => [
            'Locker room is okay, a bit small for peak hours.',
            'Some lockers were reserved for a group class.',
            'Shower area is under repair until next week.',
        ],
    ],
    'pricing' => [
        'pos' => [
            'Sulit ang membership for the price.',
            'Affordable compared to other gyms in Dasma.',
            'Worth every peso, sobrang sulit talaga.',
            'Great value for a 24/7 gym.',
        ],
        'neg' => [
            'Mahal na for what you get.',
            'Price is too high considering the broken equipment.',
            'Not worth the monthly fee anymore.',
            'Paying premium but the service feels basic.',
        ],
        'neu' => [
            'The price is about the same as other gyms nearby.',
            'Fees are fair, nothing special.',
            'Renewed my plan this week.',
        ],
    ],
    'ambience' => [
        'pos' => [
            'Good music playlist, nakaka-motivate talaga.',
            'Nice vibe, supportive ang mga regulars.',
            'Love that it is open 24/7, nakakapag-gym ako after shift.',
            'Bright, well-lit space. Makes me want to train harder.',
        ],
        'neg' => [
            'Too loud ang music, masakit sa tenga.',
            'Some people hog the equipment and nobody says anything.',
            'Lights in the weights area keep flickering, very annoying.',
            'Parking is a nightmare, walang mapag-parkan ng motor.',
        ],
        'neu' => [
            'They changed the playlist this week.',
            'Parking was full on {day} morning.',
            'The lights near the mirror area were replaced.',
            'Mostly did cardio and upper body this week.',
            'Leg day lang ang nagawa ko this week.',
            'Went {times} times this week, mostly evenings.',
            'Did my usual {lift} sessions this week.',
        ],
    ],
];

const DR_GYM_OPEN = [
    'pos' => ['Great week!', 'Solid week sa gym.', 'Ang ganda ng experience ko this week.', 'Another good week at JC Fitness.',
              'Happy with the gym lately.', 'Very satisfied.', 'Sobrang saya mag-workout dito.', 'Loving the gym this month.',
              'Best week so far.', 'No complaints at all.', 'Really enjoyed my workouts.'],
    'neg' => ['Disappointed this week.', 'Hindi maganda experience ko this week.', 'Not happy.', 'Nakakadismaya.',
              'Bad week at the gym.', 'Frustrating experience.', 'Hindi ako satisfied.', 'Really annoyed this week.'],
    'neu' => ['Normal week lang.', 'Average week.', 'Same as usual.', 'Regular week.', 'Nothing much to report.',
              'Okay naman overall.', 'Just a regular week of training.', 'Usual routine this week.'],
];
const DR_GYM_CLOSE = [
    'pos' => ['Keep it up, JC Fitness!', 'Highly recommended.', 'Babalik ako for sure.', 'Salamat sa staff!',
              'See you next week!', 'Will renew for sure.', 'Proud member here.', 'Thank you JC Fitness!'],
    'neg' => ['Please fix this.', 'Sana ayusin agad.', 'Considering other gyms na.', 'Hope management does something.',
              'Very frustrating.', 'This needs attention.', 'Hindi na ito acceptable.'],
    'neu' => ['We will see next week.', 'Babalik pa rin naman.', 'Hope they add more benches.', 'Same plan next week.',
              'Will keep going.', 'Nothing else to add.'],
];

const DR_GYM_SUGGEST = [
    'Sana magdagdag ng squat rack.', 'More fans near the cardio area please.', 'Add a water dispenser on the second floor.',
    'Sana may towel service.', 'Please replace the worn-out floor mats.', 'More 10kg and 12kg dumbbells please.',
    'Sana may parking for motorcycles.', 'Put a time limit on the cardio machines during peak hours.',
    'Add more lockers for evening members.', 'Sana may group classes on weekends.', 'More hooks for bags near the weights area.',
    'Please fix the shower heater.', 'Add a stretching area with foam rollers.', 'Sana mas malamig ang aircon sa hapon.',
    'Post the cleaning schedule at the front desk.', 'Add a second leg press machine.',
];

// ── Trainer (session rating) phrase banks — {c} = how the member names the coach ──
// topic => category rating it reflects
const DR_TRAINER_TOPIC_CAT = [
    'knowledge' => 'rating_knowledge', 'punctuality' => 'rating_punctuality', 'friendliness' => 'rating_professionalism',
    'motivation' => 'rating_motivation', 'results' => 'rating_effectiveness', 'safety' => 'rating_safety',
    'communication' => 'rating_communication', 'program' => 'rating_effectiveness', 'pricing' => null,
];
const DR_TRAINER = [
    'knowledge' => [
        'pos' => ['{c} really knows {his} stuff, sobrang detailed mag-explain ng form.', 'Very knowledgeable, explained why each exercise matters.',
                  'Ang galing ni {c} mag-correct ng form, my deadlift feels safer now.', '{c} answered all my nutrition questions clearly.',
                  'Learned so much about proper breathing and bracing today.'],
        'neg' => ['Gave me the same routine as last week, no progression at all.', 'Could not answer my questions about nutrition.',
                  'Parang walang plano yung session.', '{c} did not seem to know how to modify exercises for my back pain.'],
        'neu' => ['We focused on form today, mostly light weights.', '{c} explained the plan for next month.',
                  'Mostly technique work on the squat today.'],
    ],
    'punctuality' => [
        'pos' => ['Always on time, minsan mas maaga pa sakin.', 'Punctual and prepared, may plan na agad pagdating ko.',
                  '{c} started right on time and used every minute well.', 'Nandun na si {c} before {am}, ready na ang setup.'],
        'neg' => ['{c} was {mins} minutes late and did not even apologize.', 'Late na naman si coach, nabawasan oras ng session ko.',
                  'Started late and ended early. Not okay.', 'Third time this month na late si {c}.',
                  'Waited {mins} minutes before {c} showed up on {day}.'],
        'neu' => ['Session started a few minutes late because of the crowd.', 'We moved the session to {pm} this week.',
                  'Rescheduled from {day} to {day2}.'],
    ],
    'friendliness' => [
        'pos' => ['Super approachable and patient.', 'Mabait at hindi nakakahiya magtanong.', '{c} makes every session fun.',
                  'Very professional and respectful the whole time.'],
        'neg' => ['Busy sa phone the whole session.', 'Felt ignored, {c} was chatting with other members.',
                  'Rude when I asked to change exercises.', 'Hindi professional, nagmamadali lagi.'],
        'neu' => ['{c} was quiet today, mostly counting reps.', 'Regular session with {c}, nothing new.'],
    ],
    'motivation' => [
        'pos' => ['{c} pushes me just the right amount.', 'Ang galing mag-motivate, natapos ko lahat ng sets kahit pagod na ako.',
                  'Never thought I could do ten pull-ups. {c} believed in me.', 'High energy session, sobrang ganado ako.'],
        'neg' => ['No energy at all, parang napipilitan lang siya.', 'Zero motivation from {c}, I basically trained alone.'],
        'neu' => ['Medyo napagod ako pero sakto lang.', 'Light session today, recovery week daw.'],
    ],
    'results' => [
        'pos' => ['Down {kg} kg since I started with {c}.', 'Nakita ko na yung progress ko sa {lift}.', 'My {lift} went up by {kgup} kg this month.',
                  'Finally fitting into my old jeans, thank you {c}!', 'Lost two inches off my waist in {weeks} weeks.',
                  'Hit a new PR on {lift} today!'],
        'neg' => ['{months} months of sessions and no progress at all.', 'Walang improvement kahit sinusunod ko lahat.',
                  'My {lift} has not moved in {weeks} weeks and {c} has no answer why.'],
        'neu' => ['Weighed in today, same as last month.', 'Tracking my lifts now, will see next month.', 'Tested my {lift} max today.'],
    ],
    'safety' => [
        'pos' => ['Very careful with my knee injury, adjusted the program right away.', 'Safety first talaga, laging may spotter.',
                  '{c} always makes sure I warm up properly.'],
        'neg' => ['Pushed me too hard kahit sinabi kong masakit tuhod ko.', 'No warm-up at all, sumakit likod ko after.',
                  'Let me lift too heavy with bad form. Felt unsafe.'],
        'neu' => ['Did mobility drills for my shoulder first.', 'Lighter weights today because of my knee.'],
    ],
    'communication' => [
        'pos' => ['Clear instructions and always explains the why.', '{c} checks in with me on chat about my meals. Super helpful.',
                  'Malinaw mag-explain at hindi nakaka-pressure.'],
        'neg' => ['Hindi malinaw mag-explain.', '{c} never replies to my messages about schedule changes.',
                  'Confusing instructions, I had to watch YouTube to understand.'],
        'neu' => ['We talked about my goals for next month.', '{c} sent the routine through chat after the session.'],
    ],
    'program' => [
        'pos' => ['Sessions are well planned and never boring.', 'Iba-iba ang routine every session, hindi nakakasawa.',
                  'Love the mix of strength and conditioning.', 'The new program is challenging in a good way.',
                  'Loved the {lift} progression {c} planned for me.'],
        'neg' => ['Same exercises every single session, nakakasawa na.', 'Session felt rushed and disorganized.',
                  'Spent half the session on the {equip} while {c} was on the phone.'],
        'neu' => ['Upper body today, then stretching.', 'Regular session, {mins} minutes of strength work.', 'Leg day with {c}.',
                  'We did circuits today, then core.', '{lift} and accessories today.', 'Mostly {equip} work this {day}.'],
    ],
    'pricing' => [
        'pos' => ['Sulit ang Premium dahil kay {c}.', 'Worth the upgrade to Premium just for the sessions.'],
        'neg' => ['Not worth the Premium price with sessions like this.', 'Sayang ang bayad sa Premium.'],
        'neu' => ['Premium sessions are twice a month.', 'Used my session for this month.'],
    ],
];
const DR_TRAINER_OPEN = [
    'pos' => ['Great session today!', 'Another solid session with {c}.', 'Best coach!', 'Sulit ang session.', 'Loved today\'s workout.',
              'Amazing session!', 'So glad I got {c} as my trainer.', 'Productive session today.'],
    'neg' => ['Disappointing session.', 'Not satisfied.', 'Nakakainis today.', 'Bad experience.', 'Sayang ang session.',
              'Frustrating session.', 'Very unprofessional today.'],
    'neu' => ['Regular session.', 'Okay naman ang session.', 'Standard session today.', 'Session was fine.', 'Average session.'],
];
const DR_TRAINER_CLOSE = [
    'pos' => ['Highly recommended!', 'Thank you {c}!', 'Looking forward to the next session.', 'Salamat coach!', '10/10.',
              'Best decision I made this year.', 'Keep it up coach!'],
    'neg' => ['Might ask for a different trainer.', 'Please be more professional.', 'Sana mag-improve.', 'Not worth it.',
              'I expected more.', 'Will raise this with the front desk.'],
    'neu' => ['Same plan next session.', 'We will see next week.', 'Nothing else to add.', 'More variety next time sana.'],
];

/** How a member refers to the trainer. */
function drCoachName(\Random\Randomizer $r, string $first): string {
    return pick($r, ["Coach {$first}", "Coach {$first}", "coach {$first}", $first, "Coach " . mb_substr($first, 0, 1)]);
}

/**
 * One candidate gym review. $focus: topic emphasis weights; returns
 * ['text' => …, 'topics' => [...]].
 */
function drGymCandidate(\Random\Randomizer $r, string $sent, array $focus): array {
    $s = ['Positive' => 'pos', 'Negative' => 'neg', 'Neutral' => 'neu'][$sent];
    $nTopics = $s === 'neu' ? rint($r, 1, 2) : wpick($r, [1 => 45, 2 => 45, 3 => 10]);
    $topics = [];
    while (count($topics) < $nTopics) { $t = wpick($r, $focus); if (!in_array($t, $topics, true)) $topics[] = $t; }
    $parts = [];
    if (chance($r, $s === 'neu' ? 0.30 : 0.45)) $parts[] = pick($r, DR_GYM_OPEN[$s]);
    foreach ($topics as $t) $parts[] = pick($r, DR_GYM[$t][$s]);
    if (chance($r, $s === 'neu' ? 0.20 : 0.40)) $parts[] = pick($r, DR_GYM_CLOSE[$s]);
    return ['text' => drPolish($r, implode(' ', $parts)), 'topics' => $topics];
}

function drTrainerCandidate(\Random\Randomizer $r, string $sent, array $focus, string $coachFirst, string $his = 'his'): array {
    $s = ['Positive' => 'pos', 'Negative' => 'neg', 'Neutral' => 'neu'][$sent];
    $c = drCoachName($r, $coachFirst);
    $nTopics = $s === 'neu' ? rint($r, 1, 2) : wpick($r, [1 => 50, 2 => 42, 3 => 8]);
    $topics = [];
    while (count($topics) < $nTopics) { $t = wpick($r, $focus); if (!in_array($t, $topics, true)) $topics[] = $t; }
    $parts = [];
    if (chance($r, $s === 'neu' ? 0.30 : 0.45)) $parts[] = pick($r, DR_TRAINER_OPEN[$s]);
    foreach ($topics as $t) $parts[] = pick($r, DR_TRAINER[$t][$s]);
    if (chance($r, $s === 'neu' ? 0.20 : 0.40)) $parts[] = pick($r, DR_TRAINER_CLOSE[$s]);
    $text = str_replace(['{c}', '{his}'], [$c, $his], implode(' ', $parts));
    return ['text' => drPolish($r, $text), 'topics' => $topics];
}

/** Fills {slot}s with concrete details (equipment, times, lifts, numbers) so sentences rarely repeat. */
function drFill(\Random\Randomizer $r, string $t): string {
    $days = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];
    $d1 = pick($r, $days);
    $slots = [
        '{equip}' => fn() => pick($r, ['treadmill', 'leg press', 'cable machine', 'Smith machine', 'rowing machine', 'elliptical',
                                       'lat pulldown', 'chest press machine', 'stationary bike', 'hack squat', 'pec deck', 'leg curl machine']),
        '{am}'    => fn() => pick($r, ['5am', '5:30am', '6am', '6:30am', '7am', '8am']),
        '{pm}'    => fn() => pick($r, ['5pm', '6pm', '6:30pm', '7pm', '7:30pm', '8pm']),
        '{day}'   => fn() => $d1,
        '{day2}'  => fn() => pick($r, array_values(array_diff($days, [$d1]))),
        '{mins}'  => fn() => (string)pick($r, [10, 15, 20, 25, 30, 40]),
        '{dbkg}'  => fn() => (string)pick($r, [8, 10, 12, 15, 17.5, 20]),
        '{kg}'    => fn() => (string)pick($r, [2, 3, 4, 5, 6, 8]),
        '{kgup}'  => fn() => (string)pick($r, [5, 7.5, 10, 12.5, 15, 20]),
        '{lift}'  => fn() => pick($r, ['squat', 'bench press', 'deadlift', 'overhead press', 'hip thrust', 'pull-up', 'Romanian deadlift']),
        '{weeks}' => fn() => (string)pick($r, [4, 5, 6, 8, 10, 12]),
        '{months}'=> fn() => pick($r, ['Two', 'Three', 'Four']),
        '{n}'     => fn() => (string)pick($r, [2, 3, 4]),
        '{times}' => fn() => pick($r, ['two', 'three', 'four', 'five']),
    ];
    return preg_replace_callback('/\{(equip|am|pm|day2?|mins|dbkg|kgup|kg|lift|weeks|months|n|times)\}/', fn($m) => $slots[$m[0]](), $t);
}

/** Light, human variation: lower-case first letter sometimes, drop a final period. */
function drPolish(\Random\Randomizer $r, string $t): string {
    $t = drFill($r, $t);
    $t = trim(preg_replace('/\s+/', ' ', $t));
    if (chance($r, 0.12)) $t = mb_strtolower(mb_substr($t, 0, 1)) . mb_substr($t, 1);
    if (chance($r, 0.15)) $t = rtrim($t, '.');
    return $t;
}

// ── Sentiment classification through the app's engine, cached ──
final class SentimentCache {
    private array $map = [];
    private bool $dirty = false;
    public int $calls = 0;
    public function __construct(private string $file) {
        if (is_file($file)) $this->map = json_decode((string)file_get_contents($file), true) ?: [];
    }
    public function get(string $text): ?array { return $this->map[md5($text)] ?? null; }
    public function put(string $text, array $res): void { $this->map[md5($text)] = $res; $this->dirty = true; }
    public function save(): void {
        if ($this->dirty) { file_put_contents($this->file, json_encode($this->map)); $this->dirty = false; }
    }
    public function size(): int { return count($this->map); }

    /**
     * Classifies every uncached text with the configured service (settings.sentiment_engine →
     * includes/sentiment_functions.php), $parallel requests at a time. Returns false if the
     * service is down.
     */
    public function classifyMany(array $texts, int $parallel = 4, ?callable $tick = null): bool {
        $todo = array_values(array_unique(array_filter($texts, fn($t) => $this->get($t) === null)));
        if (!$todo) return true;
        require_once JC_ROOT . '/includes/sentiment_functions.php';
        $cfg = getSentimentEngineConfig();
        if (!sentimentServiceHealthy()) return false;
        $headers = ['Content-Type: application/json'];
        if (!empty($cfg['api_key'])) $headers[] = 'Authorization: Bearer ' . $cfg['api_key'];
        $mh = curl_multi_init(); $active = []; $i = 0; $done = 0; $n = count($todo);
        $start = function ($text) use ($mh, $cfg, $headers, &$active) {
            $ch = curl_init($cfg['service_url']);
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_HTTPHEADER => $headers,
                CURLOPT_POSTFIELDS => json_encode(['text' => $text]), CURLOPT_TIMEOUT => 60, CURLOPT_CONNECTTIMEOUT => 5]);
            curl_multi_add_handle($mh, $ch);
            $active[(int)$ch] = [$ch, $text];
        };
        while ($i < $n && count($active) < $parallel) $start($todo[$i++]);
        do {
            curl_multi_exec($mh, $running);
            curl_multi_select($mh, 0.5);
            while ($info = curl_multi_info_read($mh)) {
                $ch = $info['handle']; [, $text] = $active[(int)$ch];
                $body = curl_multi_getcontent($ch);
                $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
                curl_multi_remove_handle($mh, $ch); curl_close($ch); unset($active[(int)$ch]);
                $j = $code === 200 ? json_decode((string)$body, true) : null;
                if (is_array($j) && in_array($j['label'] ?? null, ['Positive', 'Neutral', 'Negative'], true)) {
                    $this->put($text, ['label' => $j['label'], 'score' => $j['score'] ?? null,
                                       'emotion' => $j['emotion'] ?? null, 'emotion_score' => $j['emotion_score'] ?? null]);
                    $this->calls++;
                }
                $done++;
                if ($tick) $tick($done, $n);
                if ($done % 200 === 0) $this->save();
                if ($i < $n) $start($todo[$i++]);
            }
        } while ($active);
        curl_multi_close($mh);
        $this->save();
        return true;
    }
}

/** Near-duplicate test used by the app's suspicion check (feedback_suspicion.php: ≥ 85% similar). */
function drTooSimilar(string $a, array $recent): bool {
    $a = mb_strtolower($a);
    foreach ($recent as $b) {
        similar_text($a, mb_strtolower($b), $pct);
        if ($pct >= 80.0) return true;   // stricter than the app's 85% so nothing gets flagged
    }
    return false;
}
