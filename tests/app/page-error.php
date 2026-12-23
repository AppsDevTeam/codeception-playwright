<!DOCTYPE html>
<html lang="cs">
<head><meta charset="utf-8"><title>Výjimka ve skriptu</title></head>
<body>
	<p>Stránka s výjimkou ve skriptu</p>
	<button id="throw">Výjimka</button>
	<button id="reject">Odmítnutý Promise</button>
	<script>
		document.getElementById('throw').addEventListener('click', () => { throw new TypeError('testovaci vyjimka po kliknuti') })
		document.getElementById('reject').addEventListener('click', () => { Promise.reject(new Error('testovaci odmitnuty promise')) })
		if (location.search === '?load') throw new Error('testovaci vyjimka pri nacteni')
	</script>
</body>
</html>
