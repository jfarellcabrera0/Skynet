import vue from '@vitejs/plugin-vue';
import { defineConfig } from 'vitest/config';

// In dev, the Vue app runs on Vite and proxies /api to the lab server
// (`npm run dev:server`, default :5180).
export default defineConfig({
    plugins: [vue()],
    server: {
        port: 5181,
        proxy: {
            '/api': `http://127.0.0.1:${process.env.LAB_PORT ?? 5180}`,
        },
    },
    test: {
        include: ['server/**/*.spec.ts', 'shared/**/*.spec.ts', 'src/**/*.spec.ts'],
    },
});
