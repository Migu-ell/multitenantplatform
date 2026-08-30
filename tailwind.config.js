import forms from '@tailwindcss/forms';

/** @type {import('tailwindcss').Config} */
export default {
    content: [
        './vendor/laravel/framework/src/Illuminate/Pagination/resources/views/*.blade.php',
        './storage/framework/views/*.php',
        './resources/views/**/*.blade.php',
    ],

    theme: {
        extend: {
            colors: {
                canvas: 'rgb(var(--magjp-color-canvas) / <alpha-value>)',
                surface: {
                    DEFAULT: 'rgb(var(--magjp-color-surface) / <alpha-value>)',
                    subtle: 'rgb(var(--magjp-color-surface-subtle) / <alpha-value>)',
                    strong: 'rgb(var(--magjp-color-surface-strong) / <alpha-value>)',
                },
                ink: {
                    DEFAULT: 'rgb(var(--magjp-color-ink) / <alpha-value>)',
                    muted: 'rgb(var(--magjp-color-ink-muted) / <alpha-value>)',
                },
                divider: 'rgb(var(--magjp-color-divider) / <alpha-value>)',
                'control-boundary': 'rgb(var(--magjp-color-control-boundary) / <alpha-value>)',
                primary: {
                    DEFAULT: 'rgb(var(--magjp-color-primary) / <alpha-value>)',
                    hover: 'rgb(var(--magjp-color-primary-hover) / <alpha-value>)',
                    soft: 'rgb(var(--magjp-color-primary-soft) / <alpha-value>)',
                },
                success: {
                    DEFAULT: 'rgb(var(--magjp-color-success) / <alpha-value>)',
                    soft: 'rgb(var(--magjp-color-success-soft) / <alpha-value>)',
                },
                info: {
                    DEFAULT: 'rgb(var(--magjp-color-info) / <alpha-value>)',
                    soft: 'rgb(var(--magjp-color-info-soft) / <alpha-value>)',
                },
                warning: {
                    DEFAULT: 'rgb(var(--magjp-color-warning) / <alpha-value>)',
                    soft: 'rgb(var(--magjp-color-warning-soft) / <alpha-value>)',
                },
                danger: {
                    DEFAULT: 'rgb(var(--magjp-color-danger) / <alpha-value>)',
                    soft: 'rgb(var(--magjp-color-danger-soft) / <alpha-value>)',
                },
                disabled: {
                    DEFAULT: 'rgb(var(--magjp-color-disabled-bg) / <alpha-value>)',
                    ink: 'rgb(var(--magjp-color-disabled-ink) / <alpha-value>)',
                },
                sidebar: {
                    DEFAULT: 'rgb(var(--magjp-color-sidebar) / <alpha-value>)',
                    active: 'rgb(var(--magjp-color-sidebar-active) / <alpha-value>)',
                    muted: 'rgb(var(--magjp-color-sidebar-muted) / <alpha-value>)',
                },
                focus: 'rgb(var(--magjp-color-focus) / <alpha-value>)',
            },
            fontFamily: {
                sans: [
                    'ui-sans-serif',
                    'system-ui',
                    '-apple-system',
                    'BlinkMacSystemFont',
                    '"Segoe UI"',
                    'sans-serif',
                ],
            },
            fontSize: {
                'app-display': [
                    '1.75rem',
                    {
                        lineHeight: '1.2',
                        letterSpacing: '-0.02em',
                        fontWeight: '700',
                    },
                ],
                'app-headline': [
                    '1.5rem',
                    {
                        lineHeight: '1.25',
                        letterSpacing: '-0.015em',
                        fontWeight: '600',
                    },
                ],
                'app-title': [
                    '1.125rem',
                    {
                        lineHeight: '1.35',
                        fontWeight: '600',
                    },
                ],
                'app-body': [
                    '1rem',
                    {
                        lineHeight: '1.5',
                        fontWeight: '400',
                    },
                ],
                'app-body-sm': [
                    '0.875rem',
                    {
                        lineHeight: '1.45',
                        fontWeight: '400',
                    },
                ],
                'app-label': [
                    '0.875rem',
                    {
                        lineHeight: '1.25',
                        fontWeight: '600',
                    },
                ],
                'app-data': [
                    '0.875rem',
                    {
                        lineHeight: '1.4',
                        fontWeight: '500',
                    },
                ],
            },
            borderRadius: {
                control: 'var(--magjp-radius-control)',
                surface: 'var(--magjp-radius-surface)',
                overlay: 'var(--magjp-radius-overlay)',
                pill: 'var(--magjp-radius-pill)',
            },
            boxShadow: {
                lift: 'var(--magjp-shadow-lift)',
                floating: 'var(--magjp-shadow-floating)',
                overlay: 'var(--magjp-shadow-overlay)',
            },
            transitionDuration: {
                state: 'var(--magjp-duration-state)',
            },
            maxWidth: {
                content: 'var(--magjp-content-max)',
                copy: '72ch',
            },
            minHeight: {
                control: 'var(--magjp-control-size)',
            },
            minWidth: {
                control: 'var(--magjp-control-size)',
            },
            zIndex: {
                base: '0',
                dropdown: '20',
                sticky: '30',
                backdrop: '40',
                modal: '50',
                toast: '60',
                tooltip: '70',
            },
        },
    },

    plugins: [forms],
};
