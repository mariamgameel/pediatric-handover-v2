import type { Config } from 'tailwindcss';

export default {
  darkMode: 'class',
  content: ['./index.html', './src/**/*.{ts,tsx}'],
  theme: {
    extend: {
      colors: {
        clinical: {
          50: '#f0f9fa',
          100: '#d9f0f3',
          200: '#b7e1e7',
          300: '#85cad6',
          400: '#4cacbe',
          500: '#3190a4',
          600: '#297489',
          700: '#255f71',
          800: '#254f5e',
          900: '#224350',
          950: '#122b36',
        },
      },
      fontFamily: {
        sans: [
          'Inter',
          'system-ui',
          '-apple-system',
          'BlinkMacSystemFont',
          '"Segoe UI"',
          'Roboto',
          'sans-serif',
        ],
        mono: [
          'ui-monospace',
          'SFMono-Regular',
          'Menlo',
          'Monaco',
          'Consolas',
          'monospace',
        ],
      },
    },
  },
  plugins: [],
} satisfies Config;
