const puppeteer = require('puppeteer-core');
(async () => {
  const browser = await puppeteer.launch({
    executablePath: '/usr/bin/google-chrome-stable',
    args: ['--no-sandbox', '--disable-setuid-sandbox', '--disable-dev-shm-usage', '--disable-gpu']
  });
  const page = await browser.newPage();
  await page.setViewport({ width: 540, height: 850 });

  page.on('request', req => {
    if (req.url().includes('batchexecute')) {
      console.log('REQ_METHOD:', req.method());
      console.log('REQ_POSTDATA:', req.postData());
    }
  });

  await page.goto('https://messages.google.com/disable-chat', { waitUntil: 'networkidle2' });

  // Select India
  await page.click('[role= listbox]');
  await new Promise(r => setTimeout(r, 500));
  const indiaSelector = '[role=option][data-value=in]';
  await page.waitForSelector(indiaSelector);
  await page.evaluate((sel) => {
    const el = document.querySelector(sel);
    if (el) el.scrollIntoView({ block: 'center' });
  }, indiaSelector);
  await new Promise(r => setTimeout(r, 400));
  await page.click(indiaSelector);
  await new Promise(r => setTimeout(r, 500));

  // Type phone number 9961191452
  const phoneSelector = 'input[type=tel]';
  await page.waitForSelector(phoneSelector);
  await page.click(phoneSelector, { clickCount: 3 });
  await page.type(phoneSelector, '9961191452', { delay: 40 });
  await new Promise(r => setTimeout(r, 800));

  await page.click('button[jsname=n0qONc]');
  await new Promise(r => setTimeout(r, 5000));

  await browser.close();
})();
