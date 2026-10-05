// The app's layout, building blocks and Inertia helpers, shared with plugin
// bundles through window.Inventoros (never bundled here). Cores older than
// SDK apiVersion 2 lack some building blocks; the pages fall back to native
// elements styled with the design tokens.
import { locale } from './i18n.js';

const sdk = window.Inventoros;

export const AppLayout = sdk.layouts.AppLayout;
export const { Head, Link, router, useForm, usePage } = sdk.Inertia;
export const ui = sdk.ui;
export const apiVersion = sdk.apiVersion ?? 1;

export const formatDate = (iso) => {
    if (!iso) {
        return '';
    }

    try {
        return new Intl.DateTimeFormat(locale(), { dateStyle: 'medium', timeStyle: 'short' }).format(new Date(iso));
    } catch {
        return new Date(iso).toLocaleString();
    }
};

export const formatNumber = (value) => {
    try {
        return new Intl.NumberFormat(locale()).format(value ?? 0);
    } catch {
        return String(value ?? 0);
    }
};

// Route templates come from the server with a placeholder segment.
export const fill = (template, placeholder, value) => template.replace(placeholder, encodeURIComponent(String(value)));
