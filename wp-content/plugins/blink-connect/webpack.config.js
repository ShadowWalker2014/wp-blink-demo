const defaultConfig = require('@wordpress/scripts/config/webpack.config');
const path = require('path');

module.exports = {
  ...defaultConfig,
  entry: {
    'blocks/ai-chat/index': path.resolve(__dirname, 'src/blocks/ai-chat/index.js'),
    'blocks/ai-image/index': path.resolve(__dirname, 'src/blocks/ai-image/index.js'),
    'blocks/smart-form/index': path.resolve(__dirname, 'src/blocks/smart-form/index.js'),
    'blocks/auth-button/index': path.resolve(__dirname, 'src/blocks/auth-button/index.js'),
    'blocks/realtime-chat/index': path.resolve(__dirname, 'src/blocks/realtime-chat/index.js'),
    'blocks/whiteboard/index':    path.resolve(__dirname, 'src/blocks/whiteboard/index.js'),
  },
  output: {
    ...defaultConfig.output,
    path: path.resolve(__dirname, 'build'),
  },
};
