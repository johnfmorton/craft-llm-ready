# Accessibility statement

This plugin for Craft CMS is by John F Morton. This statement covers all of John's Craft CMS plugins, including this one, and "I" in it means John. It says what standard the plugins are built to, how they're checked against it, and how to report something that's hard or impossible to use.

## What this covers

Everything the plugin adds:

- control panel screens, settings pages, utilities and dashboard widgets
- anything the plugin adds to Craft's own screens, such as a field type, an entry sidebar panel or a button
- anything the plugin outputs to your site's front end, such as a player, a widget or markup it generates

It doesn't cover:

- Craft's own control panel, which Craft reports on at https://craftcms.com/accessibility
- your site's own templates and content, including the templates you put around anything the plugin outputs

## The standard I work to

WCAG 2.2 level AA. My plugins add to the Craft control panel, which is an authoring tool, so I also follow ATAG 2.0 Part A for the parts they add. Craft works to the same standards and publishes its own reports at https://craftcms.com/accessibility, but those reports don't cover plugins.

## How far each plugin meets it

I aim for every plugin to meet WCAG 2.2 AA. I'm not claiming any plugin fully conforms until it has been reviewed against the standard and tested with assistive technology.

If a plugin has been reviewed, its changelog says when, for which version, and what the review found and fixed. Known problems that haven't been fixed yet are open issues in the plugin's GitHub repository, with "Accessibility" in the title.

## How I check

Here's how a review goes:

- I go through the plugin's control panel templates, scripts and stylesheets against WCAG 2.2 AA. For any custom widgets, I also check them against the WAI-ARIA Authoring Practices.
- I run an automated scan with axe-core on every screen the plugin adds.
- I test everything you can operate from the keyboard alone: tab order, visible focus, and no keyboard traps.
- I check reflow at 320 pixels wide, which is the same as 400% zoom on a normal screen.
- I measure contrast in the browser for any colours the plugin sets itself.
- I test with screen readers (NVDA, JAWS and VoiceOver) and with speech input where I can. If a plugin's changelog doesn't mention this, it hasn't been done for that plugin yet.

Sometimes a screen the plugin adds to fits fine on its own, but Craft's own screen around it doesn't, for example by scrolling sideways at 320 pixels. When that happens, I report it to Craft rather than counting it against the plugin.

## Tell me about a problem

If something in one of my plugins is hard or impossible for you to use, open an issue in that plugin's GitHub repository and put "Accessibility" in the title. Its README and its Plugin Store page both link to the repository. Tell me:

- which plugin and which screen you were on
- what you were trying to do
- which browser and assistive technology you use, if any

I aim to reply within five working days.

## Last reviewed

This statement was last reviewed on 11 December 2026.
