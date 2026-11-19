<!doctype html>
<html lang="en" class="dark">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<script>
  // Dark is the default; remember a light choice per browser.
  try { if (localStorage.getItem('perf-theme') === 'light') document.documentElement.classList.remove('dark') } catch (e) {}
</script>
@vite('src/app.tsx')
@inertiaHead
</head>
<body>
@inertia
</body>
</html>
