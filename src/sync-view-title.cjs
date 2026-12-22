const { writeFileSync } = require('node:fs');
const manifest = require('../package.json');

// VS Code combina los títulos del panel y de su vista única cuando son distintos.
const container = manifest.contributes.viewsContainers.activitybar.find(item => item.id === manifest.name);
const view = manifest.contributes.views[container.id].find(item => item.id === 'gvhidra-vscode.main');
const title = `GVHidra Extension v${manifest.version}`;

if (container.title !== title || view.name !== title) {
    container.title = title;
    view.name = title;
    writeFileSync(require.resolve('../package.json'), JSON.stringify(manifest, null, 2) + '\n');
}
