<!DOCTYPE html>
<html lang="cs">
<head>
	<meta charset="utf-8">
	<title>Testovací stránka</title>
	<link rel="icon" href="/favicon.svg">
</head>
<body>
	<h1>Ahoj z testovací stránky</h1>
	<p id="cookies"><?= htmlspecialchars(json_encode($_COOKIE)) ?></p>
</body>
</html>
