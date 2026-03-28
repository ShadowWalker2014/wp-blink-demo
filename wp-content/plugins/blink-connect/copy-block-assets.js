const fs = require('fs');
const path = require('path');

const blocks = ['ai-chat', 'ai-image', 'smart-form', 'auth-button'];
const srcDir = path.join(__dirname, 'src', 'blocks');
const buildDir = path.join(__dirname, 'build', 'blocks');

blocks.forEach((block) => {
  const dest = path.join(buildDir, block);
  fs.mkdirSync(dest, { recursive: true });

  ['block.json', 'render.php'].forEach((file) => {
    const src = path.join(srcDir, block, file);
    if (fs.existsSync(src)) {
      fs.copyFileSync(src, path.join(dest, file));
    }
  });
});
