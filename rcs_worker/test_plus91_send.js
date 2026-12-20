const puppeteer = require('puppeteer-core');
(async () => {
  const browser = await puppeteer.launch({
    executablePath: '/usr/bin/google-chrome-stable',
    args: ['--no-sandbox', '--disable-setuid-sandbox', '--disable-dev-shm-usage', '--disable-gpu']
  });
  const page = await browser.newPage();
  await page.setViewport({ width: 540, height: 850 });

  page.on('response', async res => {
    const u = res.url();
    if (u.includes('batchexecute')) {
      console.log('BATCHEXECUTE_STATUS:', res.status());
      try {
        const txt = await res.text();
        console.log('BATCHEXECUTE_BODY:', txt);
      } catch (e) {}
    }
  });

  await page.goto('https://messages.google.com/disable-chat', { waitUntil: 'networkidle2' });

  // Type +91 directly
  const phoneSelector = 'input[type=tel]';
  await page.waitForSelector(phoneSelector);
  await page.click(phoneSelector, { clickCount: 3 });
  await page.type(phoneSelector, '+919961191452', { delay: 40 });
  await new Promise(r => setTimeout(r, 1000));

  console.log('Clicking Send code...');
  await page.click('button[jsname= n0qONc]');
  await new Promise(r => setTimeout(r, 6000));

  const afterState = await page.evaluate(() => {
    const err = document.querySelector('.dEOOab') || document.querySelector('[aria-live=assertive]');
    const otpInput = document.querySelector('input[type=number]');
    return {
      errorText: err ? err.innerText.trim() : null,
      otpDisabled: otpInput ? otpInput.disabled : null,
      otpUnlocked: otpInput ? !otpInput.disabled : false
    };
  });
  console.log('AFTER_SUBMIT:', JSON.stringify(afterState, null, 2));

  await browser.close();
})();
