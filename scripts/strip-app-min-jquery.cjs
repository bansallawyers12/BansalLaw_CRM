/**
 * Remove embedded jQuery from public/js/app.min.js.
 * CRM layouts load public/js/jquery.min.js (jQuery 4.1.0) first; app.min.js must not overwrite it.
 */
const fs = require('fs');
const path = require('path');

const target = path.join(__dirname, '..', 'public', 'js', 'app.min.js');
const source = fs.readFileSync(target, 'utf8');

const popperStart = 'function(e,t){"object"==typeof exports&&"undefined"!=typeof module?module.exports=t():"function"==typeof define&&define.amd?define(t):e.Popper=t()}';
const marker = `}),${popperStart}`;
const strippedHeader = '/* jQuery removed — pages load public/js/jquery.min.js (jQuery 4.1.0) */\n';
const hasEmbeddedJqueryBundle = source.trimStart().startsWith('!function(e,t)') && source.includes('S.jQuery=S.$=E');
const jqueryAlreadyRemoved = source.includes('0,' + popperStart) && !hasEmbeddedJqueryBundle;

function withoutLeadingComments(text) {
    let rest = text.replace(/^\uFEFF/, '');
    while (rest.startsWith('/*')) {
        const end = rest.indexOf('*/');
        if (end === -1) {
            break;
        }
        rest = rest.slice(end + 2).replace(/^\r?\n/, '');
    }
    return rest;
}

if (jqueryAlreadyRemoved) {
    const next = strippedHeader + withoutLeadingComments(source);
    if (source !== next) {
        fs.writeFileSync(target, next);
        console.log('Updated app.min.js jQuery header to 4.1.0.');
    } else {
        console.log('app.min.js already has jQuery stripped; nothing to do.');
    }
    process.exit(0);
}

if (!hasEmbeddedJqueryBundle) {
    console.error('Could not find embedded jQuery bundle in app.min.js');
    process.exit(1);
}

const index = source.indexOf(marker);

if (index === -1) {
    console.error('Could not locate jQuery/Popper boundary in app.min.js');
    process.exit(1);
}

const stripped = source.slice(index + 3);
const prefix = '0,';
fs.writeFileSync(target, strippedHeader + prefix + stripped, 'utf8');

console.log(`Stripped jQuery from app.min.js (${source.length} -> ${strippedHeader.length + stripped.length} bytes)`);
