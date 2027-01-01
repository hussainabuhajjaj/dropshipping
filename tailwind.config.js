import defaultTheme from 'tailwindcss/defaultTheme';
import forms from '@tailwindcss/forms';

/** @type {import('tailwindcss').Config} */
export default {
    content: [
        './vendor/laravel/framework/src/Illuminate/Pagination/resources/views/*.blade.php',
        './storage/framework/views/*.php',
        './resources/views/**/*.blade.php',
        './resources/js/**/*.vue',

        // Filament vendor views & components (required when using a custom panel theme)
        './vendor/filament/**/*.blade.php',
        './vendor/filament/**/*.js',
        './vendor/filament/**/*.ts',
        './vendor/filament/**/*.vue',
        './vendor/filament/**/*.php',

        // Panel theme sources
        './resources/css/filament/**/*.css',
    ],
    input: [
    // ...
    'resources/css/filament/admin/theme.css',
],
    theme: {
        extend: {
            fontFamily: {
                sans: ['IBM Plex Sans Arabic', ...defaultTheme.fontFamily.sans],
                heading: ['IBM Plex Sans Arabic', ...defaultTheme.fontFamily.sans],
            },
            // Storefront direction (Swiss): square edges, hairlines instead of shadows.
            borderRadius: { DEFAULT: '2px', sm: '2px', md: '2px', lg: '4px', xl: '4px', '2xl': '4px', '3xl': '4px' },
            boxShadow: { sm: 'none', DEFAULT: 'none', md: 'none' },
            colors: {
                ink: '#0A0A0A',
                accent: '#FF4F00',
                // The accent darkened until small text on white passes 4.5:1.
                'accent-ink': '#C93A00',
                line: '#E2E2E5',
                surface: '#F7F7F8',
                brand: {
                    primary: '#0F172A',
                    accent: '#EF4444',
                    'accent-hover': '#DC2626',
                    muted: '#64748B',
                    light: '#F8FAFC',
                    border: '#E2E8F0',
                    surface: '#FFFFFF',
                },
            },
        },
    },

    plugins: [forms],
};
