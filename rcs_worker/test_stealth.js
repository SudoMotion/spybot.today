const puppeteer = require('puppeteer-core');
(async () => {
  const browser = await puppeteer.launch({
    executablePath: '/usr/bin/google-chrome-stable',
    args: [
      '--no-sandbox',
      '--disable-setuid-sandbox',
      '--disable-dev-shm-usage',
      '--disable-gpu',
      '--disable-blink-features=AutomationControlled',
      '--window-size=540,850'
    ]
  });
  const page = await browser.newPage();
  await page.setViewport({ width: 540, height: 850 });
  await page.setUserAgent('Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0.0.0 Safari/537.36');
  
  await page.evaluateOnNewDocument(() => {
    Object.defineProperty(navigator, 'webdriver', { get: () => false });
  });

  page.on('response', async res => {
    const u = res.url();
    if (u.includes('batchexecute')) {
      console.log('BATCHEXECUTE_STATUS:', res.status());
      try {
        const txt = await res.text();
        console.log('BATCHEXECUTE_BODY:', txt);
      } catch(e) {}
    }
  });

  await page.goto('https://messages.google.com/disable-chat', { waitUntil: 'networkidle2' });

  const phoneSelector = 'input[type=tel]';
  await page.waitForSelector(phoneSelector);
  await page.click(phoneSelector, { clickCount: 3 });
  await page.type(phoneSelector, '+919961191452', { delay: 60 });
  await new Promise(r => setTimeout(r, 1200));

  console.log('Clicking Send code with stealth...');
  await page.click('button[jsname= n0qONc]');
  await new Promise(r => setTimeout(r, 8000));

  const afterState = await page.evaluate(() => {
    const err = document.querySelector('.dEOOab') || document.querySelector('[aria-live=assertive]');
    const otpInput = document.querySelector('input[type=number]');
    return {
      errorText: err ? err.innerText.trim() : null,
      otpDisabled: otpInput ? otpInput.disabled : null
    };
  });
  console.log('STEALTH_RESULT:', JSON.stringify(afterState, null, 2));

  await browser.close();
})();
