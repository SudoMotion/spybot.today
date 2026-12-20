const puppeteer = require('puppeteer-core');
(async () => {
  try {
    const browser = await puppeteer.launch({
      executablePath: '/usr/bin/google-chrome-stable',
      args: ['--no-sandbox', '--disable-setuid-sandbox', '--disable-dev-shm-usage', '--disable-gpu']
    });
    const page = await browser.newPage();
    await page.goto('https://messages.google.com/disable-chat', { waitUntil: 'networkidle2', timeout: 30000 });
    const title = await page.title();
    console.log('PAGE_TITLE:', title);
    const inputs = await page.evaluate(() => {
      return Array.from(document.querySelectorAll('input')).map(i => ({ type: i.type, label: i.getAttribute('aria-label') || i.placeholder || i.name }));
    });
    console.log('INPUTS:', JSON.stringify(inputs));
    await browser.close();
  } catch (err) {
    console.error('TEST_ERR:', err);
    process.exit(1);
  }
})();
