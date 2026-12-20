const puppeteer = require('puppeteer-core');
(async () => {
  const browser = await puppeteer.launch({
    executablePath: '/usr/bin/google-chrome-stable',
    args: ['--no-sandbox', '--disable-setuid-sandbox', '--disable-dev-shm-usage', '--disable-gpu']
  });
  const page = await browser.newPage();
  await page.setViewport({ width: 540, height: 850 });
  await page.goto('https://messages.google.com/disable-chat', { waitUntil: 'networkidle2' });

  // Click listbox
  const lbSelector = '[role= listbox]';
  await page.click(lbSelector);
  await new Promise(r => setTimeout(r, 600));

  // Find India option coordinates and click with native mouse
  const indiaOptionSelector = '[role=option][data-value=in], [role=option][data-value=f-in]';
  await page.waitForSelector(indiaOptionSelector);
  
  // Scroll it into view
  await page.evaluate((sel) => {
    const el = document.querySelector(sel);
    if (el) el.scrollIntoView({ block: 'center' });
  }, indiaOptionSelector);
  await new Promise(r => setTimeout(r, 400));

  await page.click(indiaOptionSelector);
  await new Promise(r => setTimeout(r, 600));

  const afterClick = await page.evaluate(() => {
    const selected = document.querySelector('[role=option][aria-selected=true]');
    const input = document.querySelector('input[type=tel]');
    const lb = document.querySelector('[role=listbox]');
    return {
      selectedVal: selected ? selected.getAttribute('data-value') : null,
      selectedText: selected ? selected.innerText.trim() : null,
      lbText: lb ? lb.innerText.split('\n')[0] : null
    };
  });
  console.log('NATIVE_CLICK_RESULT:', JSON.stringify(afterClick, null, 2));

  await browser.close();
})();
