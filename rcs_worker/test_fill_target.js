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

  // Click listbox
  await page.click('[role= listbox]');
  await new Promise(r => setTimeout(r, 500));

  // Find India option
  const indiaSelector = '[role=option][data-value=in]';
  await page.waitForSelector(indiaSelector);
  await page.evaluate((sel) => {
    const el = document.querySelector(sel);
    if (el) el.scrollIntoView({ block: 'center' });
  }, indiaSelector);
  await new Promise(r => setTimeout(r, 400));
  await page.click(indiaSelector);
  await new Promise(r => setTimeout(r, 500));

  // Type phone number: 9961191452
  const phoneSelector = 'input[type=tel]';
  await page.waitForSelector(phoneSelector);
  await page.click(phoneSelector, { clickCount: 3 });
  await page.type(phoneSelector, '9961191452', { delay: 40 });
  await new Promise(r => setTimeout(r, 800));

  const inputVal = await page.evaluate(() => {
    const input = document.querySelector('input[type=tel]');
    const selected = document.querySelector('[role=option][aria-selected=true]');
    return {
      phoneFormatted: input ? input.value : null,
      selectedCountryVal: selected ? selected.getAttribute('data-value') : null,
      selectedCountryText: selected ? selected.innerText.trim() : null
    };
  });
  console.log('INPUT_STATE:', JSON.stringify(inputVal, null, 2));

  console.log('Submitting Send code...');
  await page.click('button[jsname=n0qONc]');
  await new Promise(r => setTimeout(r, 6000));

  const afterState = await page.evaluate(() => {
    const err = document.querySelector('.dEOOab') || document.querySelector('[aria-live=assertive]');
    const otpInput = document.querySelector('input[type=number]');
    return {
      errorText: err ? err.innerText.trim() : null,
      otpDisabled: otpInput ? otpInput.disabled : null
    };
  });
  console.log('AFTER_SUBMIT_STATE:', JSON.stringify(afterState, null, 2));

  await page.screenshot({ path: '/var/www/spybot.today/rcs_worker/fill_target.png' });
  await browser.close();
})();
