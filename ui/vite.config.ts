import path from 'node:path'
import tailwindcss from '@tailwindcss/vite'
import react from '@vitejs/plugin-react'
import { defineConfig } from 'vite'

// 构建产物直接落到 PHP 站点的 assets/dist，文件名固定便于页面引用。
export default defineConfig({
  plugins: [react(), tailwindcss()],
  resolve: {
    alias: { '@': path.resolve(import.meta.dirname, './src') },
  },
  build: {
    outDir: '../assets/dist',
    emptyOutDir: true,
    cssCodeSplit: false,
    rollupOptions: {
      input: path.resolve(import.meta.dirname, 'src/main.tsx'),
      output: {
        entryFileNames: 'app.js',
        chunkFileNames: 'chunk-[name].js',
        assetFileNames: (info) => {
          const names = (info as { names?: string[]; name?: string }).names
          const name = names?.[0] || (info as { name?: string }).name || ''
          if (name.endsWith('.css')) return 'app.css'
          return 'assets/[name][extname]'
        },
      },
    },
  },
})
