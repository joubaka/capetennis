'use strict';

const modern = require('glob-modern');
const pathOptions = { posix: true, windowsPathsNoEscape: process.platform === 'win32' };

// Mix 6 and globby 6 still call glob 7's callback API.
function glob(pattern, options, callback) {
    if (typeof options === 'function') {
        callback = options;
        options = {};
    }
    modern.glob(pattern, { ...pathOptions, ...options }).then(files => callback(null, files), callback);
}

glob.sync = (pattern, options) => modern.globSync(pattern, { ...pathOptions, ...options });
glob.hasMagic = (pattern, options) => modern.hasMagic(pattern, { ...pathOptions, ...options });

module.exports = glob;
