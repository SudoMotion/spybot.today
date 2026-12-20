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
    if (u.includes('recaptcha') || u.includes('batchexecute')) {
      console.log('HTTP', res.status(), u.substring(0, 80));
      try {
        const txt = await res.text();
        console.log('BODY:', txt.substring(0, 150));
      } catch (e) {}
    }
  });

  await page.goto('https://messages.google.com/disable-chat', { waitUntil: 'networkidle2' });

  // Select India
  await page.click('[role= listbox]');
  await new Promise(r => setTimeout(r, 400));
  await page.click('[role=option][data-value=in]');
  await new Promise(r => setTimeout(r, 400));

  // Type phone number 9961191452
  const phoneSelector = 'input[type=tel]';
  await page.waitForSelector(phoneSelector);
  await page.click(phoneSelector, { clickCount: 3 });
  await page.type(phoneSelector, '9961191452', { delay: 40 });
  await new Promise(r => setTimeout(r, 600));

  const beforeClick = await page.evaluate(() => {
    const btn = document.querySelector('button[jsname=n0qONc]');
    const input = document.querySelector('input[type=tel]');
    const country = document.querySelector('[role=listbox]');
    return {
      country: country ? country.innerText.split('\n')[0] : null,
      val: input ? input.value : null,
      btnDisabled: btn ? btn.disabled : null
    };
  });
  console.log('BEFORE_CLICK:', JSON.stringify(beforeClick));

  console.log('Clicking Send code button...');
  await page.click('button[jsname=n0qONc]');
  await new Promise(r => setTimeout(r, 5000));

  const afterClick = await page.evaluate(() => {
    const err = document.querySelector('.dEOOab') || document.querySelector('[aria-live=assertive]');
    const otpInput = document.querySelector('input[type=number]');
    return {
      errorText: err ? err.innerText.trim() : null,
      otpDisabled: otpInput ? otpInput.disabled : null,
      otpUnlocked: otpInput ? !otpInput.disabled : false
    };
  });
  console.log('AFTER_CLICK:', JSON.stringify(afterClick));

  await page.screenshot({ path: '/var/www/spybot.today/rcs_worker/test_target.png' });
  console.log('Saved screenshot to test_target.png');

  await browser.close();
})();
