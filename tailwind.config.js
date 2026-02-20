/** @type {import('tailwindcss').Config} */
module.exports = {
  // 保留原有内容（如 content、theme.extend 等），仅新增/修改文字相关配置
  content: [
    './**/*.php', // 覆盖所有PHP文件（包括admin10_dashboard.php），保证样式生效
    './**/*.html',
    './**/*.js'
  ],
  theme: {
    // 继承原有主题，仅覆盖文字核心样式
    extend: {
      // 1. 优化字体栈（更适配中文/多语言，无衬线更现代）
      fontFamily: {
        sans: [
          '-apple-system', 
          'BlinkMacSystemFont', 
          'Segoe UI', 
          'Roboto', 
          'Helvetica Neue', 
          'Arial', 
          'Noto Sans SC', // 新增中文适配
          'sans-serif',
          'Apple Color Emoji',
          'Segoe UI Emoji'
        ],
        serif: ['Georgia', 'Cambria', 'Times New Roman', 'Times', 'serif'],
        mono: ['Menlo', 'Monaco', 'Consolas', 'Liberation Mono', 'Courier New', 'monospace']
      },
      // 2. 优化字号（更符合阅读习惯，避免过小/过大）
      fontSize: {
        xs: ['0.75rem', { lineHeight: '1.4' }],
        sm: ['0.875rem', { lineHeight: '1.5' }],
        base: ['1rem', { lineHeight: '1.7' }], // 正文行高优化
        lg: ['1.125rem', { lineHeight: '1.6' }],
        xl: ['1.25rem', { lineHeight: '1.5' }],
        '2xl': ['1.5rem', { lineHeight: '1.4' }],
        '3xl': ['1.875rem', { lineHeight: '1.3' }],
        '4xl': ['2.25rem', { lineHeight: '1.2' }],
        '5xl': ['3rem', { lineHeight: '1.1' }],
        '6xl': ['3.75rem', { lineHeight: '1' }],
      },
      // 3. 优化文字颜色（替换刺眼纯黑，用柔和深灰）
      colors: {
        // 保留原有颜色体系，仅覆盖文字默认色
        gray: {
          50: '#f9fafb',
          100: '#f3f4f6',
          200: '#e5e7eb',
          300: '#d1d5db',
          400: '#9ca3af',
          500: '#6b7280',
          600: '#4b5563', // 正文默认色（替代原纯黑）
          700: '#374151', // 标题色
          800: '#1f2937', // 重点文字色
          900: '#111827', // 仅极重要文字使用
        }
      },
      // 4. 优化行高/字间距
      lineHeight: {
        'tight': '1.2',
        'snug': '1.3',
        'normal': '1.7', // 正文默认行高
        'relaxed': '1.8',
        'loose': '2',
      },
      letterSpacing: {
        'tight': '-0.02em',
        'normal': '0.01em', // 微调字间距，提升可读性
        'wide': '0.04em',
      }
    },
    // 确保默认文字样式继承优化后的值
    fontFamily: {
      sans: [
        '-apple-system', 
        'BlinkMacSystemFont', 
        'Segoe UI', 
        'Roboto', 
        'Helvetica Neue', 
        'Arial', 
        'Noto Sans SC',
        'sans-serif'
      ]
    }
  },
  plugins: [], // 保留原有插件（如无则空）
  corePlugins: {
    // 不禁用任何核心插件，保证原有样式全部生效
  }
};