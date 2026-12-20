const puppeteer = require('puppeteer-core');
(async () => {
  const browser = await puppeteer.launch({
    executablePath: '/usr/bin/google-chrome-stable',
    args: ['--no-sandbox', '--disable-setuid-sandbox', '--disable-dev-shm-usage', '--disable-gpu']
  });
  const page = await browser.newPage();
  await page.setViewport({ width: 540, height: 800 });

  page.on('response', async res => {
    const url = res.url();
    if (url.includes('rcs') || url.includes('recaptcha') || url.includes('batchexecute') || url.includes('RcsDeactivationPortal')) {
      console.log('NET_RES:', res.status(), url.substring(0, 100));
      try {
        const text = await res.text();
        console.log('RES_BODY:', text.substring(0, 200));
      } catch (e) {}
    }
  });

  await page.goto('https://messages.google.com/disable-chat', { waitUntil: 'networkidle2' });
  await page.waitForSelector('input[type=tel]');
  await page.type('input[type=tel]', '+916000968308', { delay: 50 });
  await new Promise(r => setTimeout(r, 1000));
  console.log('Clicking Send code...');
  await page.click('button[jsname= n0qONc]');
  await new Promise(r => setTimeout(r, 6000));
  await browser.close();
})();
