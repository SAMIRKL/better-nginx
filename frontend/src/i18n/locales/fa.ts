import type en from './en'

// keep the same shape as en.ts, typescript complains if a key is missing
const fa: typeof en = {
  app: { name: 'Better Nginx', tagline: 'همه چیز Nginx، ساده‌تر.' },
  nav: {
    dashboard: 'داشبورد',
    websites: 'وب‌سایت‌ها',
    proxy: 'پراکسی معکوس',
    ssl: 'گواهی‌های SSL',
    config: 'پیکربندی',
    logs: 'لاگ‌ها',
    monitoring: 'پایش',
    security: 'امنیت',
    php: 'مدیریت PHP',
    services: 'مدیریت سرویس‌ها',
    backups: 'پشتیبان‌ها',
    settings: 'تنظیمات',
    discovery: 'کشف سرور',
    groups: { overview: 'نمای کلی', sites: 'سایت‌ها', server: 'سرور', system: 'سیستم' },
  },
  common: {
    save: 'ذخیره', saving: 'در حال ذخیره…', cancel: 'انصراف', confirm: 'تأیید', delete: 'حذف', deleting: 'در حال حذف…',
    edit: 'ویرایش', create: 'ایجاد', creating: 'در حال ایجاد…', close: 'بستن', back: 'بازگشت', next: 'بعدی', retry: 'تلاش دوباره',
    refresh: 'بارگذاری مجدد', loading: 'در حال بارگذاری…', search: 'جستجو', yes: 'بله', no: 'خیر', enabled: 'فعال', disabled: 'غیرفعال',
    status: 'وضعیت', actions: 'عملیات', name: 'نام', type: 'نوع', path: 'مسیر', details: 'جزئیات', none: 'هیچ',
    unknown: 'نامشخص', available: 'موجود', unavailable: 'ناموجود', optional: 'اختیاری', copy: 'کپی',
    copied: 'کپی شد', download: 'دانلود', view: 'مشاهده', apply: 'اعمال', test: 'آزمایش', all: 'همه', filter: 'فیلتر',
    clear: 'پاک کردن', created: 'ایجاد شده', updated: 'به‌روز شده', never: 'هرگز', learnMore: 'بیشتر بدانید',
    somethingWrong: 'مشکلی پیش آمد', noResults: 'نتیجه‌ای نیست', typeToConfirm: 'برای تأیید {text} را بنویسید',
    readOnly: 'فقط خواندنی', advanced: 'پیشرفته', help: 'راهنما', running: 'در حال اجرا…', done: 'انجام شد', failed: 'ناموفق',
  },
  shell: {
    collapse: 'جمع کردن منو', expand: 'باز کردن منو', searchPlaceholder: 'جستجو یا رفتن به…', logout: 'خروج',
    theme: 'پوسته', light: 'روشن', dark: 'تیره', system: 'سیستم', language: 'زبان',
    mode: 'سطح تجربه', modes: { quick: 'سریع', standard: 'استاندارد', advanced: 'پیشرفته' },
    modeHelp: {
      quick: 'فقط کارهای رایج، با راهنمای گام‌به‌گام.',
      standard: 'مدیریت روزمره سرور.',
      advanced: 'دایرکتیوهای خام، ویرایشگر پیکربندی و عیب‌یابی دقیق.',
    },
    agentDown: 'ایجنت سیستم در دسترس نیست. داده‌ها فقط خواندنی نمایش داده می‌شوند و تغییرات تا برگشتن آن غیرفعال است.',
    palette: { title: 'پالت فرمان', pages: 'صفحه‌ها', actions: 'عملیات', hint: 'Enter برای اجرا · Esc برای بستن' },
  },
  auth: {
    title: 'ورود به Better Nginx', subtitle: 'با حساب مدیری که نصب‌کننده ساخته وارد شوید.',
    username: 'نام کاربری', password: 'رمز عبور', remember: 'مرا به خاطر بسپار', submit: 'ورود', submitting: 'در حال ورود…',
    show: 'نمایش', hide: 'پنهان', required: 'این فیلد الزامی است.', forgot: 'رمز را فراموش کرده‌اید؟ روی سرور {cmd} را اجرا کنید.',
  },
  nginx: {
    test: 'آزمایش پیکربندی', reload: 'بارگذاری مجدد Nginx', restart: 'راه‌اندازی مجدد Nginx', start: 'شروع Nginx', stop: 'توقف Nginx',
    testOk: 'آزمایش پیکربندی موفق بود', testFailed: 'آزمایش پیکربندی ناموفق بود', reloaded: 'Nginx دوباره بارگذاری شد',
    restarted: 'Nginx راه‌اندازی مجدد شد', actionFailed: 'عملیات Nginx ناموفق بود',
    restartConfirmTitle: 'Nginx راه‌اندازی مجدد شود؟',
    restartConfirmText: 'راه‌اندازی مجدد، اتصال‌های باز را لحظه‌ای قطع می‌کند. برای اعمال تغییرات معمولاً بارگذاری مجدد کافی است.',
  },
  websites: { create: 'ایجاد وب‌سایت' },
  proxy: { create: 'ایجاد پراکسی معکوس' },
  ssl: { issue: 'صدور گواهی SSL' },
  unavailable: {
    title: 'هنوز در دسترس نیست',
    text: 'این ماژول در این نسخه پیاده‌سازی نشده است. هیچ چیزی شبیه‌سازی نمی‌شود — پس از عرضه، داده واقعی نمایش می‌دهد.',
  },
  settings: {
    title: 'تنظیمات', subtitle: 'حساب شما، پنل و پیش‌فرض‌ها.',
    tabs: { account: 'حساب', appearance: 'ظاهر', panel: 'پنل', updates: 'به‌روزرسانی', audit: 'گزارش رویدادها' },
    profile: 'پروفایل', profileHelp: 'در گزارش رویدادها نمایش داده می‌شود.', displayName: 'نام نمایشی', email: 'ایمیل',
    password: 'رمز عبور', currentPassword: 'رمز فعلی', newPassword: 'رمز جدید',
    confirmPassword: 'تکرار رمز جدید', changePassword: 'تغییر رمز',
    passwordHelp: 'حداقل ۱۰ کاراکتر. پس از تغییر، نشست‌های دیگر خارج می‌شوند.',
    passwordChanged: 'رمز تغییر کرد', profileSaved: 'پروفایل ذخیره شد', passwordsDontMatch: 'رمزها یکسان نیستند.',
    minLength: 'حداقل {n} کاراکتر.', lastLogin: 'آخرین ورود',
  },
}

export default fa
