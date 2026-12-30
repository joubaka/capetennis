'use strict';

// html-loader 5 loads its minifier with require(), but awaits the result.
exports.minify = async (html, options = {}) => {
  const { minify } = await import('html-minifier');
  // The replacement keeps explicit type attributes. Its broader
  // removeRedundantAttributes option would also change unrelated markup.
  const { removeScriptTypeAttributes, removeStyleLinkTypeAttributes, ...supported } = options;
  return minify(html, supported);
};
