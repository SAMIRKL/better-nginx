// apply the saved theme before vue boots so there's no white flash in dark mode
try {
  var t = localStorage.getItem('bn.theme') || 'system'
  var dark = t === 'dark' || (t === 'system' && window.matchMedia('(prefers-color-scheme: dark)').matches)
  if (dark) document.documentElement.classList.add('dark')
  var l = localStorage.getItem('bn.locale')
  if (l === 'fa') { document.documentElement.lang = 'fa'; document.documentElement.dir = 'rtl' }
} catch (e) {}
