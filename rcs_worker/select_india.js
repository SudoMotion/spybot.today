const puppeteer = require('puppeteer-core');
(async () => {
  const browser = await puppeteer.launch({
    executablePath: '/usr/bin/google-chrome-stable',
    args: ['--no-sandbox', '--disable-setuid-sandbox', '--disable-dev-shm-usage', '--disable-gpu']
  });
  const page = await browser.newPage();
  await page.setViewport({ width: 540, height: 800 });
  await page.goto('https://messages.google.com/disable-chat', { waitUntil: 'networkidle2' });

  // Click country dropdown to open
  await page.click('[role= listbox]');
  await new Promise(r => setTimeout(r, 500));

  // Find and click India option [data-value=in]
  const indiaSelector = '[role=option][data-value=in]';
  await page.waitForSelector(indiaSelector, { visible: true });
  await page.click(indiaSelector);
  await new Promise(r => setTimeout(r, 500));

  // Now type the 10-digit number without +91 or with 10 digits
  await page.type('input[type=tel]', '6000968308', { delay: 50 });
  await new Promise(r => setTimeout(r, 1000));

  const afterFill = await page.evaluate(() => {
    const btn = document.querySelector('button[jsname=n0qONc]');
    const input = document.querySelector('input[type=tel]');
    const selectedCountry = document.querySelector('[role=listbox]');
    return {
      selectedText: selectedCountry ? selectedCountry.innerText.trim() : null,
      phoneVal: input ? input.value : null,
      btnDisabled: btn ? btn.disabled : null
    };
  });
  console.log('AFTER_INDIA_SELECT:', JSON.stringify(afterFill, null, 2));

  // Click Send code
  console.log('Clicking Send code with India selected...');
  await page.click('button[jsname=n0qONc]');
  await new Promise(r => setTimeout(r, 5000));

  const afterSubmit = await page.evaluate(() => {
    const errors = Array.from(document.querySelectorAll('.dEOOab, [role=alert], [aria-live=assertive]')).map(e => e.innerText.trim()).filter(Boolean);
    const otpInput = document.querySelector('input[type=number]');
    return {
      errors,
      otpDisabled: otpInput ? otpInput.disabled : null,
      otpVisible: otpInput ? otpInput.offsetParent !== null : false
    };
  });
  console.log('AFTER_SUBMIT_STATE:', JSON.stringify(afterSubmit, null, 2));

  await browser.close();
})();
