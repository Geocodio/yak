// One import line per panel file. A track adds its view by creating a file in
// this folder that calls registerDockPanel (or registerOverviewSection for a
// group of the Overview rail), and importing it here.
import './environment';
import './context';
import './preview';
import '@/threads/panels/terminal';
import './agents';
import './files';
import './review';
