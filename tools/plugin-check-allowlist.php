<?php
/**
 * Plugin Check findings that are known false positives.
 *
 * Every entry names the exact result code and file and says why it is not a
 * real problem. Never add an entry to make a real finding go away, and never
 * lower the threshold instead: the gate fails on any other error or warning.
 *
 * @package SiteChorus\Tools
 */

return array();
