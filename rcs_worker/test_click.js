const puppeteer = require('puppeteer-core');
(async () => {
  const browser = await puppeteer.launch({
    executablePath: '/usr/bin/google-chrome-stable',
    args: ['--no-sandbox', '--disable-setuid-sandbox', '--disable-dev-shm-usage', '--disable-gpu']
  });
  const page = await browser.newPage();
  await page.setViewport({ width: 540, height: 800 });
  await page.goto('https://messages.google.com/disable-chat', { waitUntil: 'networkidle2' });

  const phoneSelector = 'input[type=tel]';
  await page.waitForSelector(phoneSelector, { timeout: 10000 });
  await page.type(phoneSelector, '+916000968308', { delay: 50 });

  await new Promise(r => setTimeout(r, 1000));

  console.log('Clicking Send code button...');
  await page.click('button[jsname= n0qONc]');

  // Wait 4 seconds to observe network/DOM change
  await new Promise(r => setTimeout(r, 4000));

  const afterClickState = await page.evaluate(() => {
    const errorEl = document.querySelector('[aria-live=assertive]');
    const otpInput = document.querySelector('input[type=number]');
    const iframes = Array.from(document.querySelectorAll('iframe')).map(f => ({
      title: f.title,
      src: f.src.substring(0, 80),
      style: f.getAttribute('style')
    }));
    return {
      errorText: errorEl ? errorEl.innerText.trim() : null,
      otpDisabled: otpInput ? otpInput.disabled : null,
      bodyTextSnippet: document.body.innerText.substring(0, 300),
      iframes
    };
  });
  console.log('AFTER_CLICK_STATE:', JSON.stringify(afterClickState, null, 2));

  // Also take a screenshot to inspect visual state
  await page.screenshot({ path: '/var/www/spybot.today/rcs_worker/after_click.png' });
  console.log('Screenshot saved to after_click.png');

  await browser.close();
})();
