const puppeteer = require('puppeteer-core');
(async () => {
  const browser = await puppeteer.launch({
    executablePath: '/usr/bin/google-chrome-stable',
    args: ['--no-sandbox', '--disable-setuid-sandbox', '--disable-dev-shm-usage', '--disable-gpu']
  });
  const page = await browser.newPage();
  await page.setViewport({ width: 540, height: 800 });
  await page.goto('https://messages.google.com/disable-chat', { waitUntil: 'networkidle2' });

  // Open listbox and select India
  await page.click('[role= listbox]');
  await new Promise(r => setTimeout(r, 400));
  await page.click('[role=option][data-value=in]');
  await new Promise(r => setTimeout(r, 400));

  await page.type('input[type=tel]', '6000968308', { delay: 50 });
  await new Promise(r => setTimeout(r, 500));

  await page.click('button[jsname=n0qONc]');
  await new Promise(r => setTimeout(r, 3000));

  const iframes = await page.evaluate(() => {
    return Array.from(document.querySelectorAll('iframe')).map(f => {
      const rect = f.getBoundingClientRect();
      return {
        title: f.title,
        src: f.src.substring(0, 100),
        width: rect.width,
        height: rect.height,
        top: rect.top,
        left: rect.left,
        visible: rect.width > 0 && rect.height > 0 && window.getComputedStyle(f).visibility !== 'hidden'
      };
    });
  });
  console.log('IFRAMES_AFTER_SUBMIT:', JSON.stringify(iframes, null, 2));

  // Take screenshot
  await page.screenshot({ path: '/var/www/spybot.today/rcs_worker/recaptcha_check.png', fullPage: true });

  await browser.close();
})();
