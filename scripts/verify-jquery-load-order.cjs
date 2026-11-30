const { JSDOM } = require('jsdom');
const fs = require('fs');
const path = require('path');

const root = path.join(__dirname, '..');
const jquery = fs.readFileSync(path.join(root, 'public/js/jquery.min.js'), 'utf8');

const dom = new JSDOM('<!doctype html><html><body></body></html>', {
    runScripts: 'dangerously'
});

const { window } = dom;
const script = window.document.createElement('script');
script.textContent = jquery;
window.document.body.appendChild(script);

const version = window.jQuery && window.jQuery.fn.jquery;
const result = { version };

console.log(JSON.stringify(result));

if (result.version !== '4.1.0') {
    process.exit(1);
}
