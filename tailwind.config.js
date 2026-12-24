module.exports = {
  content: ['./resources/views/**/*.php', './public/assets/js/**/*.js'],
  theme: {
    extend: {
      fontFamily: { sans: ['Inter', 'ui-sans-serif', 'system-ui', 'sans-serif'] },
      colors: {
        ink: { 50: '#f7f7f8', 100: '#eeeef1', 200: '#d9d9e0', 300: '#b8b8c4', 400: '#8b8b9c', 500: '#6b6b7d', 600: '#525263', 700: '#3e3e4c', 800: '#26262f', 900: '#17171d', 950: '#0e0e12' },
        brand: { 50: '#f1f0ff', 100: '#e4e2ff', 200: '#cdc9ff', 300: '#aba3ff', 400: '#8a7cff', 500: '#6d55fb', 600: '#5d3cf0', 700: '#4f2ed4', 800: '#4128ab', 900: '#372787' },
      },
      boxShadow: { card: '0 1px 2px rgba(16,16,24,.04), 0 1px 3px rgba(16,16,24,.06)', pop: '0 12px 32px -8px rgba(16,16,24,.25)' },
    },
  },
  plugins: [],
};
