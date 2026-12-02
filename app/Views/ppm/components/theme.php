<script>
try {
    const saved = localStorage.getItem('ppms-theme');
    const theme = saved === 'light' || saved === 'dark' ? saved : (matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light');
    document.documentElement.dataset.bsTheme = theme;
    document.documentElement.style.colorScheme = theme;
} catch (_) { document.documentElement.dataset.bsTheme = 'light'; }
</script>
