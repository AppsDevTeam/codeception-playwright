<?php

declare(strict_types=1);

header("Content-Security-Policy: default-src 'self'; script-src 'self'");
?>
<!DOCTYPE html>
<html lang="cs">
<head><meta charset="utf-8"><title>CSP bez unsafe-eval</title></head>
<body>
	<p>Stránka s CSP</p>
	<script src="/delayed.js"></script>
</body>
</html>
