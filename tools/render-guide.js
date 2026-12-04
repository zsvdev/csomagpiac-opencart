// A telepítési útmutató PDF-je: docs/guide.html → docs/Csomagpiac-for-OpenCart-1.1-telepitesi-utmutato.pdf
// Használat: node tools/render-guide.js
// Két menet: az első PDF-ből (pdftotext) kiolvassuk a fejezetek oldalszámát, és beírjuk a tartalomjegyzékbe.
// Kell hozzá: playwright-core (npm i playwright-core vagy PLAYWRIGHT_CORE=útvonal), Chrome (CHROME=útvonal) és pdftotext.
const fs = require('fs');
const path = require('path');
const { execFileSync } = require('child_process');
const { chromium } = require(process.env.PLAYWRIGHT_CORE || 'playwright-core');

const DOCS = path.resolve(__dirname, '../docs').split(path.sep).join('/');
const OUT = DOCS + '/Csomagpiac-for-OpenCart-1.1-telepitesi-utmutato.pdf';
const footer = `<div style="width:100%;font-family:Segoe UI,Arial,sans-serif;font-size:7.5pt;color:#5f6b7a;padding:0 17mm;display:flex;justify-content:space-between">
	<span>Csomagpiac for OpenCart 1.1 – Telepítési és felhasználói útmutató</span><span><span class="pageNumber"></span> / <span class="totalPages"></span></span></div>`;

const norm = (s) => s.replace(/\s+/g, '');

(async () => {
	const browser = await chromium.launch({ executablePath: process.env.CHROME || 'C:/Program Files/Google/Chrome/Application/chrome.exe' });
	const page = await browser.newPage();
	await page.goto(require('url').pathToFileURL(DOCS + '/guide.html').href);
	await page.waitForLoadState('networkidle');
	const opts = { path: OUT, preferCSSPageSize: true, printBackground: true, displayHeaderFooter: true, headerTemplate: '<span></span>', footerTemplate: footer };

	for (let pass = 1; pass <= 2; pass++) {
		await page.pdf(opts);
		const text = execFileSync('pdftotext', ['-enc', 'UTF-8', '-layout', OUT, '-'], { maxBuffer: 64 << 20 }).toString('utf8');
		const pages = text.split('\f').map(norm);
		const titles = await page.$$eval('.toc a', (as) => as.map((a) => ({ href: a.getAttribute('href'), title: a.querySelector('.t').textContent })));
		let from = 2; // címlap és tartalom után
		const numbers = {};
		for (const t of titles) {
			// "3.1 Általános" → "3.1Általános"; "1. Bevezetés" → "1Bevezetés" (a h1-ben a szám külön span)
			const key = norm(t.title.replace(/^(\d+)\.\s/, '$1 '));
			let found = -1;
			for (let i = from; i < pages.length; i++) { if (pages[i].includes(key)) { found = i; break; } }
			if (found < 0) { console.log('NOT FOUND', t.title); continue; }
			numbers[t.href] = found + 1;
			from = found;
		}
		await page.evaluate((nums) => { document.querySelectorAll('.toc a').forEach((a) => { a.querySelector('.pg').textContent = nums[a.getAttribute('href')] || '?'; }); }, numbers);
		console.log('pass', pass, 'pages', pages.length - (pages[pages.length - 1] === '' ? 1 : 0), JSON.stringify(numbers));
	}
	await page.pdf(opts);
	await browser.close();
	console.log('saved', OUT, Math.round(fs.statSync(OUT).size / 1024), 'KB');
})().catch((e) => { console.error(e); process.exit(1); });
