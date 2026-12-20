const puppeteer = require('puppeteer-core');
(async () => {
  const browser = await puppeteer.launch({
    executablePath: '/usr/bin/google-chrome-stable',
    args: ['--no-sandbox', '--disable-setuid-sandbox', '--disable-dev-shm-usage', '--disable-gpu']
  });
  const page = await browser.newPage();
  await page.setViewport({ width: 540, height: 850 });
  await page.goto('https://messages.google.com/disable-chat', { waitUntil: 'networkidle2' });

  // Type +919961191452 directly into the input WITHOUT touching the dropdown
  const phoneSelector = 'input[type=tel]';
  await page.waitForSelector(phoneSelector);
  await page.click(phoneSelector, { clickCount: 3 });
  await page.type(phoneSelector, '+919961191452', { delay: 40 });
  await new Promise(r => setTimeout(r, 1000));

  const state = await page.evaluate(() => {
    const input = document.querySelector('input[type=tel]');
    const selected = document.querySelector('[role= option][aria-selected=true]');
    const btn = document.querySelector('button[jsname=n0qONc]');
    return {
      formatted: input ? input.value : null,
      countryVal: selected ? selected.getAttribute('data-value') : null,
      btnDisabled: btn ? btn.disabled : null
    };
  });
  console.log('STATE_AFTER_PLUS91:', JSON.stringify(state, null, 2));

  await browser.close();
})();
