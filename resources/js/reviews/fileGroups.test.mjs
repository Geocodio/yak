import assert from 'node:assert/strict';
import { test } from 'node:test';
import { folderTree, groupOf, sectionsOf } from './fileGroups.ts';

const groups = {
    code: ['app/Models/Plant.php', 'Sources/Garden/WateringSchedule.swift', 'firmware/pump.ino', 'src/pump.h', 'main.go', 'routes/web.php', 'resources/js/lib/format.ts', 'app/Contest/Latest.php'],
    screens: ['resources/js/pages/Show.tsx', 'resources/views/plant.blade.php', 'Garden/Base.lproj/Main.storyboard', 'Garden/en.lproj/Localizable.strings', 'Garden/Assets.xcassets/Leaf.imageset/Contents.json', 'public/logo.png', 'lang/en/plants.php'],
    database: ['database/migrations/2026_01_01_add_plants.php', 'db/schema.rb', 'prisma/schema.prisma', 'database/seeders/PlantSeeder.php'],
    tests: ['tests/Feature/PlantTest.php', 'GardenTests/ScheduleTests.swift', 'src/plant.test.ts', 'pump_test.go', 'spec/models/plant_spec.rb', 'resources/js/format.spec.tsx', 'tests/test_plant.py'],
    docs: ['README.md', 'docs/reminders.md', 'examples/blink/blink.ino', 'LICENSE'],
    settings: ['.github/workflows/ci.yml', 'composer.json', 'package-lock.json', 'Garden.xcodeproj/project.pbxproj', 'platformio.ini', 'Dockerfile', '.gitignore', 'vite.config.ts', 'config/app.php', 'Garden/Info.plist'],
};

for (const [group, paths] of Object.entries(groups)) {
    test(`${group} is known by path and name in any kind of project`, () => {
        for (const path of paths) {
            assert.equal(groupOf(path), group, path);
        }
    });
}

const names = (nodes) => nodes.map((node) => (node.kind === 'file' ? node.name : [node.name, names(node.children)]));

test('a folder with one folder is joined, folders stand before files', () => {
    const tree = folderTree(['app/Models/Plant.php', 'app/Console/Commands/Send.php', 'app/helpers.php', 'README.md', 'docs/deep/er/a.md'].map((path) => ({ path })));
    assert.deepEqual(names(tree), [['app', [['Console/Commands', ['Send.php']], ['Models', ['Plant.php']], 'helpers.php']], ['docs/deep/er', ['a.md']], 'README.md']);
});

test('the sections list the files in the order of the tree, without empty groups', () => {
    const files = ['tests/PlantTest.php', 'b.php', 'app/a.php'].map((path) => ({ path }));
    assert.deepEqual(sectionsOf(files, 'purpose').map(({ key, files: found }) => [key, found.map(({ path }) => path)]), [['code', ['app/a.php', 'b.php']], ['tests', ['tests/PlantTest.php']]]);
    assert.deepEqual(sectionsOf(files, 'folder').map(({ label, files: found }) => [label, found.length]), [[null, 3]]);
    assert.deepEqual(sectionsOf([], 'folder'), []);
});
