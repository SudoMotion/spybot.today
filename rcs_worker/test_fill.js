const puppeteer = require('puppeteer-core');
(async () => {
  const browser = await puppeteer.launch({
    executablePath: '/usr/bin/google-chrome-stable',
    args: ['--no-sandbox', '--disable-setuid-sandbox', '--disable-dev-shm-usage', '--disable-gpu']
  });
  const page = await browser.newPage();
  await page.setViewport({ width: 540, height: 800 });
  await page.goto('https://messages.google.com/disable-chat', { waitUntil: 'networkidle2' });

  // Use input[aria-label= Phone number] or whsOnd
  const phoneSelector = 'input[type=tel]';
  await page.waitForSelector(phoneSelector, { timeout: 10000 });
  await page.type(phoneSelector, '+916000968308', { delay: 50 });

  await new Promise(r => setTimeout(r, 1000));

  const state = await page.evaluate(() => {
    const btn = document.querySelector('button[jsname=n0qONc]');
    const input = document.querySelector('input[type=tel]');
    return {
      phoneVal: input ? input.value : null,
      btnDisabled: btn ? btn.disabled : null,
      btnText: btn ? btn.innerText.trim() : null
    };
  });
  console.log('STATE_AFTER_TYPE:', JSON.stringify(state, null, 2));
  await browser.close();
})();
