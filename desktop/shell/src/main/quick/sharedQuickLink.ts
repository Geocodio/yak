import { app } from 'electron';
import { buildSettings } from '../buildSettings';
import { QuickLink } from './QuickLink';
import { quickSocketPath } from './quickProcess';

/** The one connection of the main process to Yak Quick. */
export const quickLink = new QuickLink(quickSocketPath(app.getPath('home'), buildSettings.quickBundleIdentifier));
