<?php
require_once('library/library.php');

PHDE::debug(true);
PHDE::memory('512M');

PHTM::setZone('Asia/Dhaka');

PHMO::configure(['enabled' => true]);

// DIR::initialize(['rootDir' => '/homepages/42/d1017936617/htdocs/']);
// print DIR::getRootDir();
// PHRO::initialize('/projects/topup');
PHRO::guard();
PHRO::key("xxxxxxxxxxxxxxxxxxxxxx", false);
PHRO::track(false);

PHJT::key('xxxxxxxxxxxxxxxxxxxxxx');
PHJT::algorithm('HS512');

PHRQ::cross(true);

// PHEV::streamUI('/streamui', 3000);
// PHEV::initialize('/websocket', 'x.x.x.x', 8000);

// PHRO::track(true);

// PHFY::configure(['enabled' => true]);
// PHFY::registerRoutes();

// PHEV::usePhfy();

PHMO::devtools('/devtools', 'xxxxxxxxxxxxxxxxxxxxxx');

PHRO::ifHost('localhost', function () {
    // PHDB::$host = 'localhost';
    // PHDB::$username = '';
    // PHDB::$password = '';
    // PHDB::$dbname = '';
    // PHDB::$error = false;
    // PHEM::smtp('', 587, 'tls');
    // PHEM::smtpLogin('', '');
});

import('app:*.php');

PHML::init();

PHRO::get('/', function ($data) {
    echo "Hello World";
});

PHRO::listen(function ($code, $message, $at) {
    http_response_code($code);
    if ($code === 404) {
        echo "<h1>Oops! 404 - Page Not Found</h1>";
    } elseif ($code === 405) {
        echo "<h1>Method Not Allowed! (405)</h1>";
    } elseif ($code === 403) {
        echo "<h1>Access Denied! (403)</h1>";
    } elseif ($code === 429) {
        echo "<h1>429 Too Many Requests</h1>";
    } elseif ($code >= 500) {
        echo "<h1>Server Error</h1>";
        if (PHDE::isDebug())
            echo "<p>Reason: " . htmlspecialchars($message) . " at " . htmlspecialchars($at) . "</p>";
    } else {
        throw new Exception("[$code] " . $message . " at " . $at, $code);
    }
});

PHDE::errors(PHDE::isDebug());
?>
