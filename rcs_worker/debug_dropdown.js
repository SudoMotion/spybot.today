const puppeteer = require('puppeteer-core');
(async () => {
  const browser = await puppeteer.launch({
    executablePath: '/usr/bin/google-chrome-stable',
    args: ['--no-sandbox', '--disable-setuid-sandbox', '--disable-dev-shm-usage', '--disable-gpu']
  });
  const page = await browser.newPage();
  await page.setViewport({ width: 540, height: 850 });
  await page.goto('https://messages.google.com/disable-chat', { waitUntil: 'networkidle2' });

  // Check initial listbox text
  const initial = await page.evaluate(() => {
    const lb = document.querySelector('[role= listbox]');
    return lb ? lb.innerText.trim() : null;
  });
  console.log('INITIAL_LISTBOX:', initial);

  // Check how to trigger the select
  // Let's see all attributes and children of role=listbox
  const listboxDetails = await page.evaluate(() => {
    const lb = document.querySelector('[role=listbox]');
    const options = Array.from(document.querySelectorAll('[role=option]')).map(o => ({
      val: o.getAttribute('data-value'),
      text: o.innerText.trim(),
      id: o.id,
      selected: o.getAttribute('aria-selected')
    }));
    return {
      lbClass: lb ? lb.className : null,
      lbAction: lb ? lb.getAttribute('jsaction') : null,
      inOption: options.find(o => o.val === 'in')
    };
  });
  console.log('LB_DETAILS:', JSON.stringify(listboxDetails, null, 2));

  // Try selecting India programmatically or via scroll & click
  console.log('Attempting selection via page.evaluate...');
  const selectResult = await page.evaluate(() => {
    const inOpt = document.querySelector('[role=option][data-value=in]');
    if (!inOpt) return { found: false };
    inOpt.scrollIntoView();
    // Dispatch mousedown, mouseup, click
    inOpt.dispatchEvent(new MouseEvent('mousedown', { bubbles: true, cancelable: true }));
    inOpt.dispatchEvent(new MouseEvent('mouseup', { bubbles: true, cancelable: true }));
    inOpt.dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true }));
    return { found: true, optText: inOpt.innerText.trim() };
  });
  console.log('SELECT_RESULT:', selectResult);

  await new Promise(r => setTimeout(r, 1000));

  const afterSelect = await page.evaluate(() => {
    const lb = document.querySelector('[role=listbox]');
    const selected = document.querySelector('[role=option][aria-selected=true]');
    return {
      currentSelected: selected ? selected.innerText.trim() : null,
      currentVal: selected ? selected.getAttribute('data-value') : null
    };
  });
  console.log('AFTER_SELECT:', JSON.stringify(afterSelect, null, 2));

  await browser.close();
})();
