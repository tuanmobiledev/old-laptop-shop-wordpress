import { defineConfig } from "vite";
import react from "@vitejs/plugin-react";

// Zalo serves build output from /zapps/[APP_ID]/[VERSION]/, so assets must be relative.
// Fixed file names keep app-config.json valid across builds.
export default defineConfig({
  plugins: [react()],
  base: "./",
  build: {
    cssCodeSplit: false,
    rollupOptions: {
      output: {
        entryFileNames: "assets/[name].module.js",
        chunkFileNames: "assets/[name].module.js",
        assetFileNames: "assets/[name][extname]",
      },
    },
  },
});
