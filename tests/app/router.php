<?php

declare(strict_types=1);

// vestavěný server PHP vrací na neexistující soubor index.php, testy potřebují 404
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($path !== '/' && !is_file(__DIR__ . $path)) {
	http_response_code(404);
	return true;
}
return false;
