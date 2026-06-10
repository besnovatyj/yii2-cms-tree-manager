/*
 * Copyright (c) 2026 Besnovatyj. Licensed under the MIT License.
 */

// Сборка фронтенд-ассетов tree-manager (assets/dist/).
// @besnovatyj/tree-widget-core БАНДЛИТСЯ внутрь (схема yii2-cms-file-manager ↔ filemanager-core).
// Формат IIFE с globalName TreeWidget — ровно как собирался прежний src/widget/dist,
// чтобы TreeAsset/TreeWidget.php работали без изменений поведения.

import * as esbuild from 'esbuild';
import path from 'path';
import {fileURLToPath} from 'url';

const __filename = fileURLToPath(import.meta.url);
const __dirname = path.dirname(__filename);

async function build() {
  try {
    await esbuild.build({
      entryPoints: [path.resolve(__dirname, 'assets/src/index.ts')],
      bundle: true,
      outfile: path.resolve(__dirname, 'assets/dist/index.js'),
      format: 'iife',
      globalName: 'TreeWidget',
      target: 'es2020',
      platform: 'browser',
      minify: true,
      sourcemap: true,
    });

    await esbuild.build({
      entryPoints: [path.resolve(__dirname, 'assets/src/styles.css')],
      bundle: true,
      outfile: path.resolve(__dirname, 'assets/dist/styles.css'),
      minify: true,
    });

    console.log('✅ yii2-cms-tree-manager (assets/dist) собран');
  } catch (e) {
    console.error(`💥 Ошибка сборки yii2-cms-tree-manager: ${e.message}`);
    process.exit(1);
  }
}

build();
