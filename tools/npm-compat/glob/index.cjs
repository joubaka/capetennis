'use strict';

const modern = require('glob-modern');

// Mix 6 and globby 6 still call glob 7's callback API.
function glob(pattern, options, callback) {
    if (typeof options === 'function') {
        callback = options;
        options = {};
    }
    modern.glob(pattern, options).then(files => callback(null, files), callback);
}

glob.sync = modern.globSync;
glob.hasMagic = modern.hasMagic;

module.exports = glob;
