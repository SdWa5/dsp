import { t } from './i18n.js';
// What the editor head's state light says, from GET /api/measuring.

/**
 * The light's state and text: "on" (red, keep quiet) while a test signal plays or a take records, "listening" while
 * only the realtime analyzer's live capture holds the audio interface, "off" otherwise. A take beside a listening
 * analyzer stays red, and the text names both.
 */
export function describeMeasuring({ measuring, listening }) {
    if (measuring && listening) {
        return { state: 'on', text: t("Measuring: keep quiet. Analyzer listening (holds the audio interface)") };
    }
    if (measuring) {
        return { state: 'on', text: t("Measuring: keep quiet") };
    }
    if (listening) {
        return { state: 'listening', text: t("Analyzer listening (holds the audio interface)") };
    }

    return { state: 'off', text: t("No measurement running") };
}
