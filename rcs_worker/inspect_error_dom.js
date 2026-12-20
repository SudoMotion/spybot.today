const puppeteer = require('puppeteer-core');
(async () => {
  const browser = await puppeteer.launch({
    executablePath: '/usr/bin/google-chrome-stable',
    args: ['--no-sandbox', '--disable-setuid-sandbox', '--disable-dev-shm-usage', '--disable-gpu']
  });
  const page = await browser.newPage();
  await page.setViewport({ width: 540, height: 800 });
  await page.goto('https://messages.google.com/disable-chat', { waitUntil: 'networkidle2' });

  // Select India
  await page.click('[role= listbox]');
  await new Promise(r => setTimeout(r, 400));
  await page.click('[role=option][data-value=in]');
  await new Promise(r => setTimeout(r, 400));

  await page.type('input[type=tel]', '6000968308', { delay: 50 });
  await new Promise(r => setTimeout(r, 500));

  await page.click('button[jsname=n0qONc]');
  await new Promise(r => setTimeout(r, 4000));

  const errorDetails = await page.evaluate(() => {
    const errorEl = document.querySelector('.dEOOab') || document.querySelector('[aria-live=assertive]');
    return {
      errorText: errorEl ? errorEl.innerText.trim() : null,
      errorHTML: errorEl ? errorEl.outerHTML : null,
      parentHTML: errorEl && errorEl.parentElement ? errorEl.parentElement.innerHTML : null
    };
  });
  console.log('ERROR_DETAILS:', JSON.stringify(errorDetails, null, 2));
  await browser.close();
})();
