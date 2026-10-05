// Runtime UI bundle of the CSV Import/Export plugin.
//
// Inventoros imports dist/plugin.js while the plugin is active and calls this
// default export with an SDK scoped to the plugin (see the core guide,
// docs/PLUGIN_DEVELOPMENT.md, "The runtime bundle").
import Index from './pages/Index.vue';
import Run from './pages/Run.vue';
import Templates from './pages/Templates.vue';
import Schedules from './pages/Schedules.vue';
import { installMessages } from './i18n.js';
import './styles.css';

export default function setup(plugin) {
    installMessages(plugin);

    // Supplies the pages registered with register_page() in CsvImportExportPlugin.php.
    plugin.registerPage('Index', Index);
    plugin.registerPage('Run', Run);
    plugin.registerPage('Templates', Templates);
    plugin.registerPage('Schedules', Schedules);
}
