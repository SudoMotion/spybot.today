const puppeteer = require('puppeteer-core');
(async () => {
  const browser = await puppeteer.launch({
    executablePath: '/usr/bin/google-chrome-stable',
    args: ['--no-sandbox', '--disable-setuid-sandbox', '--disable-dev-shm-usage', '--disable-gpu']
  });
  const page = await browser.newPage();
  await page.setViewport({ width: 540, height: 800 });
  await page.goto('https://messages.google.com/disable-chat', { waitUntil: 'networkidle2' });

  await page.waitForSelector('input[type=tel]');
  await page.type('input[type=tel]', '+916000968308', { delay: 50 });
  await new Promise(r => setTimeout(r, 1000));
  await page.click('button[jsname= n0qONc]');
  await new Promise(r => setTimeout(r, 4000));

  const pageState = await page.evaluate(() => {
    const allText = document.body.innerText;
    const errors = Array.from(document.querySelectorAll('.dEOOab, [role=alert], [aria-live=assertive]')).map(e => e.innerText.trim()).filter(Boolean);
    const otpInput = document.querySelector('input[type=number]');
    return {
      errors,
      otpDisabled: otpInput ? otpInput.disabled : null,
      textSnippets: allText.split('\n').filter(t => t.trim().length > 0)
    };
  });
  console.log('RESULT_STATE:', JSON.stringify(pageState, null, 2));
  await browser.close();
})();
