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
    if (u.includes('batchexecute') || u.includes('reload')) {
      console.log('RES:', res.status(), u.substring(0, 70));
      try {
        const txt = await res.text();
        console.log('BODY_SNIP:', txt.substring(0, 150));
      } catch(e) {}
    }
  });

  await page.goto('https://messages.google.com/disable-chat', { waitUntil: 'networkidle2' });

  const phoneSelector = 'input[type=tel]';
  await page.waitForSelector(phoneSelector);
  await page.click(phoneSelector, { clickCount: 3 });
  await page.type(phoneSelector, '+919961191452', { delay: 40 });
  await new Promise(r => setTimeout(r, 1200));

  console.log('Clicking Send code...');
  await page.click('button[jsname= n0qONc]');
  await new Promise(r => setTimeout(r, 8000));

  const pageDetails = await page.evaluate(() => {
    const otpInput = document.querySelector('input[type=number]');
    const errorEl = document.querySelector('.dEOOab') || document.querySelector('[aria-live=assertive]');
    const sendBtn = document.querySelector('button[jsname=n0qONc]');
    return {
      otpDisabled: otpInput ? otpInput.disabled : null,
      errorText: errorEl ? errorEl.innerText.trim() : null,
      sendBtnDisabled: sendBtn ? sendBtn.disabled : null,
      visibleText: document.body.innerText.substring(0, 400)
    };
  });
  console.log('PAGE_DETAILS:', JSON.stringify(pageDetails, null, 2));

  await page.screenshot({ path: '/var/www/spybot.today/rcs_worker/plus91_result.png' });
  await browser.close();
})();
