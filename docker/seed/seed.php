<?php
/**
 * evo-saas-demo seed and scenario tool. Runs in the `evo-seed` container (compose.yaml), called
 * by bin/demo.sh:
 *
 *   seed                  Frame & Light: Latte templates, sections, articles and courses with their
 *                         `access_level` (aPaywall's TV), pictures, the level groups and the
 *                         private Gold lessons, the members-only page, the three tier readers, the
 *                         membership manager, MCP tokens and the Inspector catalogue; idempotent
 *                         (natural keys)
 *   verify                privateweb flags, the readers' levels, apaywall:check, no aPaywall
 *                         warnings, the site settings, the MCP tokens
 *   tier EMAIL LEVEL      give a reader a level of aPaywall's `levels` (free|silver|gold here):
 *                         \UserManager::setGroups with the reader's full group list
 *   level EMAIL           a reader's level code (verify saves it before it changes the level)
 *   tokens                the eMCP tokens of the admin and the membership manager
 *   page-id PATH          the document id of a site path (/basics/light-and-exposure/)
 *   clear-cache           clear the CMS caches, the page cache included
 *
 * Each step that touches EVO runs in its own PHP process as www-data, like web requests. The levels
 * and their user groups are aPaywall's `levels` setting (docker/evo/aPaywall.php); prices and the
 * document groups each level reads live in the stand package, EvoSaasDemo\Tiers.
 */

declare(strict_types=1);

const SITE_NAME = 'Frame & Light';
const SENDER = 'hello@framelight.example.test';
const STATE_FILE = '/var/www/html/core/custom/demo-seed.json';
const COVERS = '/var/www/html/assets/site/covers';
/** The Latte sources in the image (docker/site/views); the web container copies them to views/. */
const VIEWS = '/usr/local/share/evo-demo/views';
/** Templates of cacheable pages, held in the database (see stepSite). */
const CACHED_TEMPLATES = ['site-article'];

/**
 * Sections of the start page: alias => [title, intro, level of their articles]. Every article is a public
 * document: below its level aPaywall shows the first paragraph and the upgrade block.
 */
const SECTIONS = [
    'basics' => ['Basics', 'Light, exposure and framing, explained from the start. Free for everyone.', 'free'],
    'critiques' => ['Critiques', 'Real frames, looked at closely: what works, what does not, and what to try next.', 'silver'],
    'techniques' => ['Techniques', 'Step-by-step methods for sharper, cleaner and better lit pictures.', 'silver'],
    'courses' => ['Courses', 'Video courses in short lessons. The course pages are open; the lessons are included in Gold.', 'gold'],
];

/** Document groups of earlier versions of the stand, removed on a re-seed (the articles were private until aPaywall). */
const RETIRED_DOCUMENT_GROUPS = ['Member articles'];

/** Articles by section: alias => [title, intro, paragraphs]. Short, original texts. */
const ARTICLES = [
    'basics' => [
        'light-and-exposure' => ['Light and exposure', 'Every photograph is a measured amount of light. Here is how the camera measures it.', [
            'A camera does one thing: it lets light fall on a sensor for a while. Exposure is the total amount of light that arrives, and three controls decide it: how wide the lens opens, how long the shutter stays open, and how strongly the sensor amplifies the signal.',
            'Open the aperture by one stop and you double the light. Halve the shutter time and you take that stop away again. The picture looks equally bright, but it is not the same picture: depth of field and motion have changed.',
            'Start by letting the camera choose the exposure, then watch what it picked. When a bright sky turns your subject into a silhouette, the meter did exactly what it was built to do. Exposure compensation is how you tell it what you meant.',
        ]],
        'aperture-and-depth-of-field' => ['Aperture and depth of field', 'Why a wide aperture blurs the background, and when you want it not to.', [
            'The aperture is a hole of adjustable size. The f-number is the focal length divided by its diameter, which is why a small number means a large opening.',
            'A wide opening gives a shallow zone of sharpness: the eyes are crisp, the ears are already soft. Close the aperture and the zone grows, until diffraction starts to soften everything a little.',
            'For a portrait try f/2.8 and focus on the nearest eye. For a landscape try f/8 and focus a third of the way into the scene.',
        ]],
        'framing-a-subject' => ['Framing a subject', 'Where you put the subject matters as much as what it is.', [
            'Placing a subject in the middle of the frame is not wrong; it is calm and direct. Moving it off centre adds tension and leaves room for what the subject looks at.',
            'Look at the edges before you press the shutter. A branch cutting into the corner or a horizon that tilts by two degrees pulls the eye away from what you wanted to show.',
            'Get closer than feels polite. Most first pictures are taken from too far away.',
        ]],
        'white-balance' => ['White balance in plain words', 'Light has a colour. Your eyes ignore it; your camera has to be told.', [
            'Candle light is orange, shade under a blue sky is blue, and your brain corrects both without asking. The sensor records them as they are.',
            'Automatic white balance guesses well in daylight and badly at sunset, where it tends to remove the warmth you came for. Daylight or cloudy presets keep it.',
            'Shoot raw and the choice stays open: white balance is then a slider, not a decision.',
        ]],
    ],
    'critiques' => [
        'a-street-portrait-at-dusk' => ['A street portrait at dusk', 'A strong face, a busy background, and light that is fading by the minute.', [
            'The reader sent a portrait of a flower seller taken just after sunset. The expression is the reason the picture works: a half smile, eyes straight into the lens.',
            'The background competes. A red shop sign sits right next to her head, and at f/5.6 it is sharp enough to read. One step to the left would have put a dark doorway behind her instead.',
            'The light is soft and blue, and the white balance kept it. Warming it by a few hundred kelvin in the raw file would bring the skin back without losing the evening mood.',
        ]],
        'a-misty-lake-at-sunrise' => ['A misty lake at sunrise', 'Quiet, almost monochrome, and one jetty too many.', [
            'Fog does half the work in a landscape: it simplifies. The reader used it well, with layers of trees fading into grey.',
            'Two jetties enter the frame from the left and both lead the eye out of the picture. Cropping the lower one gives the image a single line to follow.',
            'The exposure is a little dark. Fog fools the meter into making white look grey; plus two thirds of a stop would have kept it white.',
        ]],
        'a-market-stall-in-harsh-noon-light' => ['A market stall in harsh noon light', 'Hard shadows, bright fruit, and a lesson in where to stand.', [
            'Noon light is often called bad light. It is only hard light, and hard light suits strong shapes and saturated colour, which a fruit stall has plenty of.',
            'The problem is the seller: his eyes are in deep shadow under the awning. Either fill them with a reflector or let them go completely and make the picture about the fruit.',
            'A lower angle would have hidden the plastic crates in the foreground and put the oranges against the dark awning instead.',
        ]],
    ],
    'techniques' => [
        'focus-stacking-for-landscapes' => ['Focus stacking for landscapes', 'Sharp from the flowers at your feet to the mountains, without f/22.', [
            'Take three to six frames from a tripod, moving the focus from near to far, with the same exposure for each.',
            'Software then picks the sharpest part of every frame and blends them. Wind is the enemy: moving grass leaves ghosts.',
            'Use f/8 or f/11, where the lens is at its sharpest, and let the stack provide the depth.',
        ]],
        'using-a-reflector' => ['Using a reflector', 'The cheapest light you will ever own.', [
            'A reflector bounces existing light back into the shadows. White is soft and natural, silver is strong and crisp, gold warms the skin.',
            'Hold it below the face and slightly to the side, and watch the shadows under the eyes lift. Too low and the light starts to look like a campfire story.',
            'Outdoors, put the sun behind your subject and use the reflector as the main light. The hair glows and nobody squints.',
        ]],
        'reading-the-histogram' => ['Reading the histogram', 'The graph that tells you whether your highlights survived.', [
            'The histogram counts pixels by brightness: shadows on the left, highlights on the right. It is a better judge of exposure than a bright screen in sunlight.',
            'A peak pressed against the right edge means clipped highlights: pure white with no detail left. Against the left edge, pure black.',
            'There is no correct shape. A snow scene sits to the right, a night street to the left. What matters is what touches the edges.',
        ]],
    ],
];

/** Gold courses: alias => [title, intro, description, document group, lessons alias => [title, intro, paragraphs]]. */
const COURSES = [
    'night-photography' => ['Night photography', 'From the first long exposure to star trails and city lights, in three lessons.',
        'Night photography is mostly patience and a tripod. This course starts with long exposures, moves to the night sky and ends in the city, where artificial light is the subject.',
        'Course: Night photography', [
            'long-exposures-after-dark' => ['Long exposures after dark', 'Tripod, remote release and the first thirty-second exposure.', [
                'Set the camera on a tripod, switch off stabilisation and use a two-second timer so your finger does not shake the picture.',
                'Start at ISO 400, f/8 and thirty seconds, then adjust one value at a time and compare the results on the histogram.',
                'Focus manually: autofocus hunts in the dark. Use live view, zoom in on a distant light and turn the ring until it is a point.',
            ]],
            'star-trails-and-the-milky-way' => ['Star trails and the Milky Way', 'Two ways to photograph the sky: frozen points or long arcs.', [
                'To keep stars as points, divide 500 by your focal length: on a 20 mm lens, about twenty-five seconds is the limit before they streak.',
                'For trails, take a hundred thirty-second frames in a row and stack them. The sky turns around the pole star.',
                'Find a dark place, check the moon calendar, and give your eyes twenty minutes to adapt.',
            ]],
            'city-lights-and-light-trails' => ['City lights and light trails', 'Traffic as a brush, the blue hour as a background.', [
                'Arrive for the blue hour, about twenty minutes after sunset, when the sky still has colour and the street lights are on.',
                'A bridge over a busy road gives you lines of red and white. Four to eight seconds is long enough for a car to cross the frame.',
                'Bracket the exposures: the brightest signs and the darkest corners rarely fit in one frame.',
            ]],
        ]],
    'portraits' => ['Portraits', 'Window light, posing and a single flash: portraits that look like the person.',
        'A good portrait is a conversation that the camera happens to record. This course covers the light, the pose and the simplest studio you can build at home.',
        'Course: Portraits', [
            'window-light-portraits' => ['Window light portraits', 'The best soft box is the window you already have.', [
                'Place your subject a metre from a window with no direct sun, turned forty-five degrees towards it.',
                'The far side of the face falls into shadow. Keep it for drama, or fill it with a white sheet of card.',
                'Expose for the bright side of the face and let the room behind go dark.',
            ]],
            'posing-hands-and-shoulders' => ['Posing hands and shoulders', 'Small changes that make people look relaxed.', [
                'Turn the shoulders away from the camera and the face back towards it. The body looks slimmer and the pose has direction.',
                'Give hands something to do: a cup, a collar, a pocket. Hands with no task look like they are waiting.',
                'Talk the whole time. People stiffen in silence.',
            ]],
            'a-one-light-studio' => ['A one-light studio', 'One flash, one umbrella, one wall.', [
                'Put the flash in a shoot-through umbrella, high and to one side, aimed down at the face.',
                'Keep the subject two metres from the wall so the shadow falls on the floor, not behind the head.',
                'Set the camera to its sync speed and f/5.6, and change only the flash power until the skin looks right.',
            ]],
        ]],
];

/** Site pages: alias => [title, template alias, content]. All uncached: they depend on the reader or the request. */
const PAGES = [
    'pricing' => ['Tiers and prices', 'site-pricing', ''],
    'login' => ['Sign in', 'site-login', ''],
    'register' => ['Join free', 'site-login', ''],
    'reset-password' => ['Choose a new password', 'site-login', ''],
    'account' => ['Your account', 'site-account', ''],
    'members-only' => ['Members only', 'site-members-only', ''],
    'not-found' => ['Page not found', 'site-page', '<p>We could not find this page. <a href="/">Back to Frame &amp; Light</a>.</p>'],
];

const TEMPLATES = [
    'site-home' => 'Site: home', 'site-section' => 'Site: section', 'site-article' => 'Site: article', 'site-course' => 'Site: course',
    'site-lesson' => 'Site: lesson', 'site-pricing' => 'Site: pricing', 'site-login' => 'Site: sign in', 'site-account' => 'Site: account',
    'site-members-only' => 'Site: members only', 'site-page' => 'Site: page',
];

/** The three tier readers: role 0, e-mail as username; their tier is their EVO group. */
const READERS = [
    'jana' => ['email' => 'jana.test@example.test', 'first_name' => 'Jana', 'last_name' => 'Free', 'tier' => 'free'],
    'silvia' => ['email' => 'silvia.test@example.test', 'first_name' => 'Silvia', 'last_name' => 'Silver', 'tier' => 'silver'],
    'gustav' => ['email' => 'gustav.test@example.test', 'first_name' => 'Gustav', 'last_name' => 'Gold', 'tier' => 'gold'],
];

const MANAGER = ['username' => 'manager', 'email' => 'manager@example.test', 'name' => 'Mira Manager', 'role' => 'Membership manager'];

/** Content, readers and their groups, document access; no templates, code, settings or roles. */
const MANAGER_PERMISSIONS = ['frames', 'home', 'help', 'about', 'error_dialog', 'widget_recent_info', 'widget_online_info',
    'change_password', 'save_password', 'view_document', 'new_document', 'edit_document', 'save_document', 'publish_document',
    'delete_document', 'view_unpublished', 'empty_cache', 'file_manager', 'assets_images', 'new_user', 'edit_user', 'save_user',
    'delete_user', 'access_permissions', 'manage_groups', 'manage_document_permissions', 'emcp'];

$action = $argv[1] ?? 'seed';

// ------------------------------------------------------------------ helpers (no EVO needed)

function say(string $line = ''): void
{
    fwrite(STDOUT, $line . PHP_EOL);
}

function fail(string $line): never
{
    fwrite(STDERR, 'FAILED: ' . $line . PHP_EOL);
    exit(1);
}

function secretFile(string $env): string
{
    $file = (string) getenv($env);
    $value = $file !== '' && is_readable($file) ? trim((string) file_get_contents($file)) : '';
    return $value !== '' ? $value : fail("$env is not readable");
}

/** @return array{status:int, json:mixed, body:string, headers:array<string,string>} */
function http(string $method, string $url, array $headers = [], ?string $body = null, int $timeout = 30): array
{
    $ch = curl_init($url);
    $responseHeaders = [];
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $headers, CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => $timeout, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$responseHeaders): int {
            if (str_contains($line, ':')) {
                [$k, $v] = explode(':', $line, 2);
                $responseHeaders[strtolower(trim($k))] = trim($v);
            }
            return strlen($line);
        }]);
    if ($body !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    }
    $raw = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $error = curl_error($ch);
    curl_close($ch);
    if ($raw === false) {
        return ['status' => 0, 'json' => null, 'body' => $error, 'headers' => []];
    }
    return ['status' => $status, 'json' => json_decode((string) $raw, true), 'body' => (string) $raw, 'headers' => $responseHeaders];
}

function state(?array $merge = null): array
{
    $state = is_file(STATE_FILE) ? (json_decode((string) file_get_contents(STATE_FILE), true) ?: []) : [];
    if ($merge !== null) {
        $state = array_replace_recursive($state, $merge);
        file_put_contents(STATE_FILE, json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . PHP_EOL);
        @chown(STATE_FILE, 'www-data');
        @chmod(STATE_FILE, 0640);
    }
    return $state;
}

/** Runs one step of this script in a fresh PHP process, as www-data like the site itself. */
function step(string $name, string ...$args): void
{
    passthru(stepCommand($name, ...$args), $code);
    if ($code !== 0) {
        fail("step $name exited with $code");
    }
}

function stepCommand(string $name, string ...$args): string
{
    return 'su -s /bin/sh www-data -c ' . escapeshellarg('php ' . escapeshellarg(__FILE__) . ' step ' . escapeshellarg($name)
        . ($args ? ' ' . implode(' ', array_map('escapeshellarg', $args)) : ''));
}

function publicUrl(): string
{
    return rtrim((string) (getenv('EVO_PUBLIC_URL') ?: 'http://localhost:8631'), '/');
}

// ------------------------------------------------------------------------- EVO-side steps

function bootEvo(): void
{
    define('EVO_API_MODE', true);
    define('IN_INSTALL_MODE', false);
    define('IN_MANAGER_MODE', true);
    chdir('/var/www/html/core');
    require '/var/www/html/core/bootstrap.php';
    evo();
}

function db(): \Illuminate\Database\Connection
{
    return \Illuminate\Support\Facades\DB::connection();
}

/** Only the columns a table has: the schema differs a little between CMS versions. */
function columns(string $table, array $row): array
{
    static $listing = [];
    $listing[$table] ??= array_flip(db()->getSchemaBuilder()->getColumnListing($table));
    return array_intersect_key($row, $listing[$table]);
}

function setting(string $name, string $value): void
{
    db()->table('system_settings')->updateOrInsert(['setting_name' => $name], ['setting_value' => $value]);
}

function templateId(string $alias): int
{
    return (int) db()->table('site_templates')->where('templatealias', $alias)->value('id');
}

/** A document, found by alias and parent; created or updated to the given fields. */
function page(string $alias, int $parent, array $fields): int
{
    $now = time();
    $fields += ['published' => 1, 'cacheable' => 0, 'searchable' => 1, 'richtext' => 0, 'hidemenu' => 0, 'isfolder' => 0,
        'type' => 'document', 'contentType' => 'text/html', 'alias_visible' => 1, 'editedon' => $now];
    $id = db()->table('site_content')->where('alias', $alias)->where('parent', $parent)->where('deleted', 0)->value('id');
    if ($id === null) {
        $id = db()->table('site_content')->insertGetId($fields + ['alias' => $alias, 'parent' => $parent, 'createdon' => $now,
            'publishedon' => $now, 'content' => '', 'introtext' => '', 'createdby' => 1, 'editedby' => 1, 'publishedby' => 1]);
    } else {
        db()->table('site_content')->where('id', $id)->update($fields);
    }
    return (int) $id;
}

function paragraphs(array $texts): string
{
    return implode("\n", array_map(static fn (string $p) => '<p>' . htmlspecialchars($p, ENT_QUOTES | ENT_HTML5) . '</p>', $texts));
}

function levels(): \Elcreator\aPaywall\Levels\Levels
{
    return paywall()->levels();
}

/** aPaywall's access level TV on the article, course and lesson templates, its options from the levels (as `apaywall:tv`). */
function accessTv(): int
{
    $templates = array_map('templateId', ['site-article', 'site-course', 'site-lesson']);
    return app(\Elcreator\aPaywall\Support\TvSync::class)->sync(levels(), (string) config('cms.settings.aPaywall.tv', 'access_level'),
        'Access level', 'Readers below this level see the first paragraph and an upgrade offer instead of the text.', $templates);
}

function setAccess(int $tv, int $document, string $level): void
{
    db()->table('site_tmplvar_contentvalues')->updateOrInsert(['tmplvarid' => $tv, 'contentid' => $document], ['value' => $level]);
}

/** A cover picture drawn with GD (the stand's own artwork, no third-party photos). */
function drawCover(string $alias, string $scene, string $label): void
{
    $file = COVERS . "/$alias.jpg";
    if (is_file($file)) {
        return;
    }
    [$w, $h] = [1200, 750];
    $img = imagecreatetruecolor($w, $h);
    $rgb = static fn (string $hex) => array_map('hexdec', str_split(ltrim($hex, '#'), 2));
    $c = static fn (string $hex, int $alpha = 0) => imagecolorallocatealpha($img, ...[...$rgb($hex), $alpha]);
    $seed = crc32($alias);
    $palettes = ['day' => ['#9cc3d5', '#f6e7c1', '#4f6d5a', '#2f4538'], 'dusk' => ['#2b3a55', '#c47a1c', '#3c3241', '#1d1a24'],
        'night' => ['#0f1724', '#1d2a3a', '#22303f', '#101820'], 'studio' => ['#e9e1d4', '#c9b79c', '#7a5c3e', '#3a2c20']];
    [$sky, $glow, $land, $deep] = $palettes[$scene];
    for ($y = 0; $y < $h; $y++) { // vertical gradient sky -> glow
        $t = min(1, $y / ($h * 0.7));
        $a = $rgb($sky);
        $b = $rgb($glow);
        imageline($img, 0, $y, $w, $y, imagecolorallocate($img, (int) ($a[0] + ($b[0] - $a[0]) * $t), (int) ($a[1] + ($b[1] - $a[1]) * $t), (int) ($a[2] + ($b[2] - $a[2]) * $t)));
    }
    if ($scene === 'night') {
        mt_srand($seed);
        for ($i = 0; $i < 160; $i++) {
            imagefilledellipse($img, mt_rand(0, $w), mt_rand(0, (int) ($h * 0.6)), 3, 3, $c('#f3efe6', mt_rand(0, 60)));
        }
        imagefilledellipse($img, 900, 160, 90, 90, $c('#ffe7b0'));
    } elseif ($scene === 'studio') {
        imagefilledellipse($img, 600, 330, 260, 300, $c($land));
        imagefilledellipse($img, 600, 760, 640, 520, $c($deep));
        imagefilledrectangle($img, 80, 80, 240, 300, $c('#ffffff', 60));
    } else {
        imagefilledellipse($img, 300 + $seed % 600, 300, 160, 160, $c('#fff3cf', 20));
    }
    if ($scene !== 'studio') {
        $points = [0, $h];
        mt_srand($seed);
        for ($x = 0; $x <= $w; $x += 120) {
            array_push($points, $x, (int) ($h * 0.55 + mt_rand(-70, 70)));
        }
        array_push($points, $w, $h);
        imagefilledpolygon($img, $points, $c($land));
        imagefilledrectangle($img, 0, (int) ($h * 0.82), $w, $h, $c($deep));
    }
    imagestring($img, 5, 30, 30, 'Frame & Light', $c('#ffffff'));
    imagestring($img, 5, 30, $h - 40, $label, $c('#ffffff'));
    @mkdir(COVERS, 0775, true);
    imagejpeg($img, $file, 84);
    imagedestroy($img);
}

/** Templates, sections, articles, courses and lessons, pages, the site settings. */
function stepSite(): void
{
    $schema = db()->getSchemaBuilder();
    foreach (TEMPLATES as $alias => $name) {
        if (templateId($alias) === 0) {
            db()->table('site_templates')->insert(['templatename' => $name, 'templatealias' => $alias, 'description' => 'views/' . $alias . '.latte',
                'content' => '', 'selectable' => 1, 'createdon' => time(), 'editedon' => time()]);
        }
        // Template code lives in views/<alias>.latte, pinned to Latte (Evolution CMS 3.5 template source "file").
        // Except the article: the core never caches a page rendered from a file template (it sets cacheable = 0),
        // so the article template is held in the database, loaded from the same file on every seed run.
        $inDatabase = in_array($alias, CACHED_TEMPLATES, true);
        db()->table('site_templates')->where('templatealias', $alias)->update(array_filter([
            'templatesource' => $schema->hasColumn('site_templates', 'templatesource') ? ($inDatabase ? 'db' : 'file') : null,
            'templatefileextension' => $schema->hasColumn('site_templates', 'templatefileextension') ? ($inDatabase ? '' : 'latte') : null,
            'content' => $inDatabase ? (string) file_get_contents(VIEWS . "/$alias.latte") : null], static fn ($v) => $v !== null));
    }
    $tv = accessTv();
    $root = 1;
    // The start page's alias stays out of the section URLs (/basics/light-and-exposure/).
    db()->table('site_content')->where('id', $root)->update(['pagetitle' => SITE_NAME, 'longtitle' => 'A photography school',
        'introtext' => 'Articles on light, exposure and composition, critiques and video courses.', 'alias' => 'home', 'alias_visible' => 0,
        'template' => templateId('site-home'), 'cacheable' => 0, 'published' => 1, 'content' => '', 'editedon' => time()]);

    $ids = ['sections' => [], 'articles' => [], 'courses' => [], 'lessons' => []];
    $menu = 1;
    foreach (SECTIONS as $alias => [$title, $intro, $access]) {
        $ids['sections'][$alias] = page($alias, $root, ['pagetitle' => $title, 'introtext' => $intro, 'isfolder' => 1,
            'template' => templateId('site-section'), 'menuindex' => $menu++]);
    }
    foreach (ARTICLES as $section => $articles) {
        $access = SECTIONS[$section][2];
        $n = 0;
        foreach ($articles as $alias => [$title, $intro, $body]) {
            // Basics stay cacheable on purpose: verify proves the page cache never hands one reader's variant to another.
            $id = page($alias, $ids['sections'][$section], ['pagetitle' => $title, 'introtext' => $intro, 'content' => paragraphs($body),
                'template' => templateId('site-article'), 'menuindex' => $n++, 'cacheable' => $section === 'basics' ? 1 : 0]);
            setAccess($tv, $id, $access);
            drawCover($alias, $section === 'basics' ? 'day' : ($section === 'critiques' ? 'dusk' : 'studio'), $title);
            $ids['articles'][$alias] = $id;
        }
    }
    $n = 0;
    foreach (COURSES as $course => [$title, $intro, $description, , $lessons]) {
        $courseId = page($course, $ids['sections']['courses'], ['pagetitle' => $title, 'introtext' => $intro,
            'content' => paragraphs([$description]), 'template' => templateId('site-course'), 'menuindex' => $n++, 'isfolder' => 1]);
        setAccess($tv, $courseId, 'gold');
        drawCover($course, $course === 'night-photography' ? 'night' : 'studio', $title);
        $ids['courses'][$course] = $courseId;
        $m = 0;
        foreach ($lessons as $alias => [$lessonTitle, $lessonIntro, $body]) {
            $id = page($alias, $courseId, ['pagetitle' => $lessonTitle, 'introtext' => $lessonIntro, 'content' => paragraphs($body),
                'template' => templateId('site-lesson'), 'menuindex' => $m++]);
            setAccess($tv, $id, 'gold');
            drawCover($alias, $course === 'night-photography' ? 'night' : 'studio', $lessonTitle);
            $ids['lessons'][$alias] = $id;
        }
    }
    $pages = [];
    $i = 50;
    foreach (PAGES as $alias => [$title, $template, $content]) {
        $pages[$alias] = page($alias, 0, ['pagetitle' => $title, 'template' => templateId($template), 'hidemenu' => 1, 'menuindex' => $i++,
            'searchable' => in_array($alias, ['pricing', 'register'], true) ? 1 : 0, 'content' => $content]);
    }
    $settings = [
        'site_name' => SITE_NAME, 'friendly_urls' => '1', 'use_alias_path' => '1', 'friendly_url_suffix' => '/',
        // The page cache is on (off on a fresh install), so the cacheable Basics articles really come from it.
        'enable_cache' => '1', 'cache_type' => '2',
        'chunk_processor' => 'aLatteX', 'error_page' => (string) $pages['not-found'], 'site_start' => (string) $root,
        // A refused member page answers 401 with the upsell page (Members only), not the sign-in form.
        'unauthorized_page' => (string) $pages['members-only'], 'server_protocol' => 'http',
        // Every mail of the site goes to Mailpit.
        'email_method' => 'smtp', 'smtp_host' => 'mailpit', 'smtp_port' => '1025', 'smtp_auth' => '0', 'smtp_secure' => 'none',
        'smtp_autotls' => '0', 'emailsender' => SENDER,
    ];
    foreach ($settings as $name => $value) {
        setting($name, $value);
    }
    state(['evo' => $ids + ['pages' => $pages, 'access_tv' => $tv]]);
    say('EVO: Latte templates ' . implode(', ', array_keys(TEMPLATES)));
    say('EVO: sections ' . implode(', ', array_keys(SECTIONS)) . '; ' . count($ids['articles']) . ' articles, ' . count($ids['courses'])
        . ' courses with ' . count($ids['lessons']) . ' lessons; TV access_level; pictures drawn with GD');
    say('EVO: pages ' . implode(', ', array_keys($pages)) . '; unauthorized_page = members-only; mail to Mailpit from ' . SENDER);
}

/**
 * Levels as EVO groups: the user group of each level (aPaywall's `levels`), a private document group per
 * course (its lessons), web access between them, privateweb. The articles stay public (teaser).
 */
function stepTiers(): void
{
    $state = state()['evo'];
    $userGroups = [];
    foreach (levels()->groupNames() as $name) {
        $userGroups[$name] = (int) (db()->table('membergroup_names')->where('name', $name)->value('id')
            ?? db()->table('membergroup_names')->insertGetId(['name' => $name]));
    }
    // Earlier stands kept the members' articles private: they leave that group, so the core no longer answers 401
    // there. Any other document in it stays, and so do the group and its access.
    foreach (db()->table('documentgroup_names')->whereIn('name', RETIRED_DOCUMENT_GROUPS)->pluck('id') as $retired) {
        $members = db()->table('document_groups')->where('document_group', $retired)->pluck('document')->all();
        $plan = \EvoSaasDemo\RetiredGroup::plan($members, array_values($state['articles']));
        db()->table('document_groups')->where('document_group', $retired)->whereIn('document', $plan['remove'])->delete();
        if ($plan['drop']) {
            db()->table('membergroup_access')->where('documentgroup', $retired)->delete();
            db()->table('documentgroup_names')->where('id', $retired)->delete();
        }
    }
    $documentGroups = [];
    $members = [];
    // One group per course (lessons only; the course page stays public), so a single course can later be sold on its own.
    foreach (COURSES as [, , , $group, $lessons]) {
        foreach (array_keys($lessons) as $alias) {
            $members[$group][] = $state['lessons'][$alias];
        }
    }
    foreach ($members as $group => $documents) {
        $id = db()->table('documentgroup_names')->where('name', $group)->value('id')
            ?? db()->table('documentgroup_names')->insertGetId(columns('documentgroup_names', ['name' => $group, 'private_memgroup' => 0, 'private_webgroup' => 1]));
        $documentGroups[$group] = (int) $id;
        db()->table('document_groups')->where('document_group', $id)->whereNotIn('document', $documents)->delete();
        foreach ($documents as $document) {
            db()->table('document_groups')->updateOrInsert(['document_group' => $id, 'document' => $document]);
        }
    }
    $access = \EvoSaasDemo\Tiers::accessByGroup(app(\EvoSaasDemo\Site::class)->levels());
    foreach ($access as $userGroup => $groups) {
        foreach ($groups as $group) {
            db()->table('membergroup_access')->updateOrInsert(['membergroup' => $userGroups[$userGroup], 'documentgroup' => $documentGroups[$group]],
                ['context' => 1]); // 1 = web
        }
    }
    // Saved past the manager, so the core does not derive privateweb itself: recompute it (3.5.9+), for the seed's own
    // documents only, so nothing else on the site changes its privacy.
    $seeded = array_merge(array_values($state['articles']), array_values($state['courses']), array_values($state['lessons']));
    foreach ($seeded as $document) {
        \EvolutionCMS\Support\DocumentPrivacy::refresh((int) $document, \EvolutionCMS\Support\DocumentPrivacy::WEB);
    }
    evo()->clearCache('full');
    state(['tiers' => ['user_groups' => $userGroups, 'document_groups' => $documentGroups]]);
    foreach (levels()->all() as $level) {
        foreach ($level->groups as $userGroup) {
            say("Levels: $level->code = user group \"$userGroup\" (#{$userGroups[$userGroup]})"
                . (($access[$userGroup] ?? []) === [] ? '' : ', reads ' . implode(', ', array_map(static fn ($g) => "\"$g\"", $access[$userGroup]))));
        }
    }
    say('Tiers: privateweb recomputed (DocumentPrivacy::refresh) on ' . count($seeded) . ' seeded documents: '
        . db()->table('site_content')->whereIn('id', $seeded)->where('privateweb', 1)->count() . ' private');
}

/** A reader or manager account: an EVO user that can sign in (verified). */
function user(array $c, string $password, ?string $username = null): int
{
    $username ??= $c['email'];
    $id = db()->table('users')->where('username', $username)->value('id');
    $hash = evo()->getPasswordHash()->HashPassword($password);
    if ($id === null) {
        $id = db()->table('users')->insertGetId(['username' => $username, 'password' => $hash, 'cachepwd' => '',
            'refresh_token' => '', 'access_token' => '', 'valid_to' => null, 'verified_key' => '']);
        db()->table('user_attributes')->insert(columns('user_attributes', ['internalKey' => $id, 'fullname' => "{$c['first_name']} {$c['last_name']}",
            'first_name' => $c['first_name'], 'last_name' => $c['last_name'], 'email' => $c['email'], 'phone' => '', 'mobilephone' => '',
            'city' => '', 'street' => '', 'zip' => '', 'country' => '', 'state' => '', 'fax' => '', 'photo' => '', 'sessionid' => '',
            'role' => 0, 'verified' => 1, 'createdon' => time(), 'editedon' => time()]));
    } else {
        db()->table('users')->where('id', $id)->update(['password' => $hash]);
    }
    return (int) $id;
}

/**
 * Gives a user a level: \UserManager::setGroups replaces every group, so the groups that are not level groups go
 * back in. The access revision tells aPaywall to reload the reader's session groups on their next request.
 */
function setTier(int $userId, string $tier): array
{
    $before = paywall()->level($userId);
    $levelGroupIds = db()->table('membergroup_names')->whereIn('name', levels()->groupNames())->pluck('id')->map(static fn ($v) => (int) $v)->all();
    $group = levels()->get($tier)?->groups[0] ?? null;
    $target = $group === null ? null : (int) db()->table('membergroup_names')->where('name', $group)->value('id');
    $current = db()->table('member_groups')->where('member', $userId)->pluck('user_group')->map(static fn ($v) => (int) $v)->all();
    \UserManager::setGroups(['id' => $userId, 'groups' => \EvoSaasDemo\Tiers::mergeGroups($current, $levelGroupIds, $target)]);
    app(\Elcreator\aPaywall\Access\AccessRevision::class)->bump($userId);
    return [$before, paywall()->level($userId)];
}

/** The readers, the Membership manager role and its user. */
function stepUsers(): void
{
    $readers = [];
    foreach (READERS as $key => $r) {
        $id = user($r, secretFile(strtoupper($key) . '_PASSWORD_FILE'));
        setTier($id, $r['tier']);
        $readers[$key] = $id;
        say(sprintf('EVO: reader %-26s #%-3d %s', $r['email'], $id, paywall()->level($id)));
    }
    $role = db()->table('user_roles')->where('name', MANAGER['role'])->value('id')
        ?? db()->table('user_roles')->insertGetId(['name' => MANAGER['role'],
            'description' => 'Content, readers and their groups (tiers), document access; no templates, code or system settings']);
    db()->table('role_permissions')->where('role_id', $role)->whereNotIn('permission', MANAGER_PERMISSIONS)->delete();
    foreach (MANAGER_PERMISSIONS as $permission) {
        db()->table('role_permissions')->updateOrInsert(['role_id' => $role, 'permission' => $permission], ['updated_at' => now()]);
    }
    $manager = user(['email' => MANAGER['email'], 'first_name' => 'Mira', 'last_name' => 'Manager'], secretFile('MANAGER_PASSWORD_FILE'), MANAGER['username']);
    db()->table('user_attributes')->where('internalKey', $manager)->update(['role' => $role, 'fullname' => MANAGER['name']]);
    state(['evo' => ['readers' => $readers, 'manager' => ['id' => $manager, 'role' => (int) $role]]]);
    say('EVO: manager user ' . MANAGER['username'] . " (#$manager), role " . MANAGER['role'] . " (#$role): " . implode(', ', MANAGER_PERMISSIONS));
}

/** eMCP tokens: the admin and the membership manager. Plain text only in the state file. */
function stepTokens(): void
{
    $state = state();
    $out = [];
    foreach (['admin' => 1, 'manager' => $state['evo']['manager']['id']] as $who => $userId) {
        $existing = $state['mcp'][$who] ?? null;
        $valid = $existing !== null && db()->table('emcp_tokens')->where('id', $existing['id'])->whereNull('revoked_at')->exists();
        if (!$valid) {
            $user = \EvolutionCMS\Models\User::query()->findOrFail($userId);
            $scopes = $who === 'admin' ? ['mcp:read', 'mcp:call', 'mcp:write'] : ['mcp:read', 'mcp:call'];
            $issued = app(\EvolutionCMS\eMCP\Services\TokenService::class)->issue($user, "evo-saas-demo $who", $scopes, null);
            $existing = ['id' => $issued['token']->id ?? $issued['id'] ?? null, 'token' => $issued['plaintext'], 'scopes' => $scopes, 'user' => $userId];
        }
        $out[$who] = $existing;
    }
    state(['mcp' => $out]);
    say('eMCP: tokens for admin (' . implode(' ', $out['admin']['scopes']) . ') and membership manager (' . implode(' ', $out['manager']['scopes'])
        . '); endpoint ' . publicUrl() . '/mcp/content; bin/demo.sh credentials prints them');
}

function stepTier(string $email, string $tier): void
{
    levels()->has($tier) || fail('the level is one of ' . implode(', ', levels()->codes()));
    $id = (int) db()->table('user_attributes')->where('email', $email)->value('internalKey');
    $id > 0 || fail("no user with the e-mail $email");
    [$before, $after] = setTier($id, $tier);
    $groups = app(\Elcreator\aPaywall\Access\MembershipRepository::class)->groupNames($id);
    say("$email: $before -> $after (groups: " . (implode(', ', $groups) ?: 'none') . ')');
    say('The reader\'s next request counts with the new level, in the same session: aPaywall reloads the session\'s');
    say('groups on every page (no new sign-in).');
}

function stepLevel(string $email): void
{
    $id = (int) db()->table('user_attributes')->where('email', $email)->value('internalKey');
    $id > 0 || fail("no user with the e-mail $email");
    say(paywall()->level($id));
}

function stepVerify(): void
{
    $state = state();
    $ok = true;
    $check = static function (string $what, bool $pass) use (&$ok): void {
        say(($pass ? '  ok    ' : '  FAIL  ') . $what);
        $ok = $ok && $pass;
    };
    $flags = db()->table('site_content')->pluck('privateweb', 'id')->map(static fn ($v) => (int) $v)->all();
    $private = array_values($state['evo']['lessons']);
    $public = array_merge(array_values($state['evo']['articles']), array_values($state['evo']['courses']));
    $check('privateweb = 1 on ' . count($private) . ' Gold lessons',
        array_sum(array_map(static fn ($id) => $flags[$id] ?? 0, $private)) === count($private));
    $check('privateweb = 0 on ' . count($public) . ' articles and course pages (the members\' articles show a teaser)',
        array_sum(array_map(static fn ($id) => $flags[$id] ?? 0, $public)) === 0);
    $levels = [];
    foreach (ARTICLES as $section => $articles) {
        foreach (array_keys($articles) as $alias) {
            $levels[SECTIONS[$section][2]][] = paywall()->requiredLevel($state['evo']['articles'][$alias]);
        }
    }
    $levels['gold'] = array_map(static fn ($id) => paywall()->requiredLevel($id), array_values($state['evo']['lessons']));
    foreach ($levels as $need => $found) {
        $check(count($found) . " pages need $need (aPaywall)", array_unique($found) === [$need]);
    }
    $check('unauthorized_page is Members only', (int) evo()->getConfig('unauthorized_page') === $state['evo']['pages']['members-only']);
    foreach (READERS as $key => $r) {
        $level = paywall()->level($state['evo']['readers'][$key]);
        $check("{$r['email']} is $level (seeded {$r['tier']})", $level === $r['tier']);
    }
    // aPaywall's snippets print nothing on a failure and log it: no warning may be there.
    $warnings = db()->table('event_log')->where('source', 'aPaywall')->count();
    $check("no aPaywall warning in the event log ($warnings)", $warnings === 0);
    foreach (['admin', 'manager'] as $who) {
        $check("eMCP token of $who is valid", db()->table('emcp_tokens')->where('id', $state['mcp'][$who]['id'] ?? 0)->whereNull('revoked_at')->exists());
    }
    $ok || fail('a check failed; see above (bin/demo.sh tier resets a reader, bin/demo.sh seed the rest)');
}

/** The document id behind a site path, walking the aliases from the start page. */
function stepPageId(string $path): void
{
    $parent = 1;
    $id = 0;
    foreach (array_values(array_filter(explode('/', trim($path, '/')))) as $alias) {
        $id = (int) db()->table('site_content')->where('alias', $alias)->where('parent', $parent)->where('deleted', 0)->value('id');
        $parent = $id;
    }
    say((string) $id);
}

function inspectorCatalogue(): void
{
    $mcp = state()['mcp'];
    $file = '/inspector-home/mcp.json';
    $url = publicUrl() . '/mcp/content';
    $servers = ['evo-saas-manager' => ['type' => 'streamable-http', 'url' => $url, 'headers' => ['Authorization' => 'Bearer ' . $mcp['manager']['token']]],
        'evo-saas-admin' => ['type' => 'streamable-http', 'url' => $url, 'headers' => ['Authorization' => 'Bearer ' . $mcp['admin']['token']]]];
    if (is_dir(dirname($file))) {
        file_put_contents($file, json_encode(['mcpServers' => $servers], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL);
        chmod($file, 0644);
        say('MCP Inspector: servers evo-saas-manager and evo-saas-admin in its catalogue (' . $url . ')');
    }
}

if ($action === 'step') {
    bootEvo();
    $args = array_slice($argv, 3);
    match ($argv[2] ?? '') {
        'site' => stepSite(),
        'tiers' => stepTiers(),
        'users' => stepUsers(),
        'tokens' => stepTokens(),
        'tier' => stepTier($args[0], $args[1]),
        'level' => stepLevel($args[0]),
        'verify' => stepVerify(),
        'page-id' => stepPageId($args[0]),
        'clear-cache' => evo()->clearCache('full'),
        default => fail('unknown step ' . ($argv[2] ?? '')),
    };
    exit(0);
}

if (!is_file(STATE_FILE) && $action === 'seed') {
    state([]);
    @chown(STATE_FILE, 'www-data');
}

switch ($action) {
    case 'seed':
        step('site');
        step('tiers');
        step('users');
        step('tokens');
        inspectorCatalogue();
        step('clear-cache');
        say();
        say('Seed complete. bin/demo.sh credentials prints the sign-ins and tokens; docs/scenarios/ has the walkthroughs.');
        exit(0);

    case 'verify':
        // The levels against the EVO groups, as a site owner would check them.
        passthru('cd /var/www/html/core && su -s /bin/sh www-data -c ' . escapeshellarg('php artisan apaywall:check'), $code);
        $code === 0 || fail('apaywall:check');
        step('verify');
        exit(0);

    case 'tier':
        step('tier', $argv[2] ?? fail('usage: tier EMAIL free|silver|gold'), $argv[3] ?? fail('usage: tier EMAIL free|silver|gold'));
        exit(0);

    case 'level':
        step('level', $argv[2] ?? fail('usage: level EMAIL'));
        exit(0);

    case 'page-id':
        step('page-id', $argv[2] ?? fail('usage: page-id PATH'));
        exit(0);

    case 'clear-cache':
        step('clear-cache');
        exit(0);

    case 'tokens':
        foreach (state()['mcp'] ?? [] as $who => $t) {
            say(sprintf('%-8s %s  (%s)', $who, $t['token'], implode(' ', $t['scopes'])));
        }
        exit(0);
}

fail('usage: seed.php seed|verify|tier|level|tokens|page-id|clear-cache');
