# Changelog

## [0.7.2](https://github.com/sightpress/core/compare/0.7.1...0.7.2) (2026-12-15)


### Bug fixes

* publish only the theme file types core serves (H-1.2) ([#209](https://github.com/sightpress/core/issues/209)) ([3f1cb0b](https://github.com/sightpress/core/commit/3f1cb0bf6cd5b5b156fa13a40e92d26fbf86cba2)), closes [#187](https://github.com/sightpress/core/issues/187)
* rate limits and phone number hashes refuse to work without a key (H-1.2) ([#207](https://github.com/sightpress/core/issues/207)) ([5273750](https://github.com/sightpress/core/commit/5273750256345c84656f3452c852235a64a7aa62)), closes [#186](https://github.com/sightpress/core/issues/186)
* system:check warns about debug mode in production and a weak APP_SECRET (H-1.2) ([#208](https://github.com/sightpress/core/issues/208)) ([868d641](https://github.com/sightpress/core/commit/868d64152dcf319962d34b673208ef3d7990ddc6)), closes [#185](https://github.com/sightpress/core/issues/185)
* update the assistant's help index from the documentation ([#212](https://github.com/sightpress/core/issues/212)) ([d5b0a83](https://github.com/sightpress/core/commit/d5b0a831aef1a157d85c2dd10a41d8a2d268c511))


### Documentation

* accept the stage-6 ADRs (0094–0108) ([#216](https://github.com/sightpress/core/issues/216)) ([29c1acf](https://github.com/sightpress/core/commit/29c1acf7191f26577d8e1faba051548956169373))

## [0.7.1](https://github.com/sightpress/core/compare/0.7.0...0.7.1) (2026-12-14)


### Bug fixes

* site:migrate gives upgraded sites the permissions a release adds ([#210](https://github.com/sightpress/core/issues/210)) ([e3ac643](https://github.com/sightpress/core/commit/e3ac643273805d8ab78487e6ab3a10d784627116))

## [0.7.0](https://github.com/sightpress/core/compare/0.6.0...0.7.0) (2026-12-12)


### Features

* edit a page as HTML (PE-2) ([#166](https://github.com/sightpress/core/issues/166)) ([62d5ebb](https://github.com/sightpress/core/commit/62d5ebbee0023b852eb7936b2c53035d81ebe0f5))
* edit a page as Markdown (PE-1) ([#165](https://github.com/sightpress/core/issues/165)) ([f79a2d1](https://github.com/sightpress/core/commit/f79a2d1a44038a8c825470d1c99120d1d375e358))
* edit a page as text only, with its two warnings (PE-3) ([#167](https://github.com/sightpress/core/issues/167)) ([1a45f27](https://github.com/sightpress/core/commit/1a45f272a49fa3956821fc5d4d6d1aabfc0e07b5))
* page editors' foundations: block documents, refs, moved blocks and Edit as (PE-0) ([#163](https://github.com/sightpress/core/issues/163)) ([57749d8](https://github.com/sightpress/core/commit/57749d84dc1a0b6b319150b02ac0e345b933d8de))
* public pages from a page cache that is purged the moment content changes, and module-interface 0.7 (MI-0.7, H-2.1) ([#171](https://github.com/sightpress/core/issues/171)) ([13f3368](https://github.com/sightpress/core/commit/13f336886ddf7ac6fb1d2ed2713abea0cbed9a10))


### Bug fixes

* admin pages speak the language they are shown in, and the demo site has social profiles ([#199](https://github.com/sightpress/core/issues/199)) ([90d6470](https://github.com/sightpress/core/commit/90d64703537f54632f975d557f16848b91949811))
* changing or removing a mobile number always asks for the two-step code first ([#202](https://github.com/sightpress/core/issues/202)) ([3b71ab8](https://github.com/sightpress/core/commit/3b71ab84dc31c6659d2fb21451cc3969d7967dfe))
* no personal data in any error message, page or log line (H-1.8) ([#180](https://github.com/sightpress/core/issues/180)) ([0882dbb](https://github.com/sightpress/core/commit/0882dbb0d69ea082c82489af2d1324b14ca78d95))
* page cache security review (H-1.9) ([#182](https://github.com/sightpress/core/issues/182)) ([b041900](https://github.com/sightpress/core/commit/b041900c71c008a26cad26b222672ac43963e1ca))
* shared rate limits, trusted proxies and accounts under attack (H-1.4) ([#195](https://github.com/sightpress/core/issues/195)) ([b8301f5](https://github.com/sightpress/core/commit/b8301f533a712b5b2d1ad32a898d88b280cba863))
* SSRF guard for every outbound request (H-1.6) ([#181](https://github.com/sightpress/core/issues/181)) ([e446144](https://github.com/sightpress/core/commit/e44614496eb9cd1236113a09b95af63d10fbcf41))
* update the assistant's help index from the documentation ([#161](https://github.com/sightpress/core/issues/161)) ([e5c92e7](https://github.com/sightpress/core/commit/e5c92e7dbe13abdff11511ea0a10eeffcb29330e))


### Performance

* admin screens read a screenful at a time on a large site (H-2.9) ([#178](https://github.com/sightpress/core/issues/178)) ([74534f7](https://github.com/sightpress/core/commit/74534f7439eb84352f6bf106065b06e24beb5d57))
* responsive images, main picture first, image_attributes() for themes (H-2.6) ([#173](https://github.com/sightpress/core/issues/173)) ([920c1e2](https://github.com/sightpress/core/commit/920c1e2a1a629a979e05576e381169b2ccf54e6c))
* search under 200 ms on a 10,000-page site, checked on every engine (H-2.5) ([#174](https://github.com/sightpress/core/issues/174)) ([dcd8665](https://github.com/sightpress/core/commit/dcd866551eeb8f0cdd1d93da908161b94e234560))
* settings, menus, features, redirects and permissions from the read cache (H-2.3) ([#176](https://github.com/sightpress/core/issues/176)) ([4e3bb73](https://github.com/sightpress/core/commit/4e3bb7311b69064af8958c609489539c08daf2ae))
* versioned immutable assets, no render-blocking scripts (H-2.8) ([#172](https://github.com/sightpress/core/issues/172)) ([25c665c](https://github.com/sightpress/core/commit/25c665cf8b36fd08506c4404c1e2f4ad4c4c7e84))


### Documentation

* a site's own daily text message cap is set with the whole provider in site:sms:set ([#198](https://github.com/sightpress/core/issues/198)) ([749f3c9](https://github.com/sightpress/core/commit/749f3c991ea157861ba6b9f24d50b895674c5253))
* H-1.0 threat model and security review map (ADR 0094) ([#162](https://github.com/sightpress/core/issues/162)) ([682382e](https://github.com/sightpress/core/commit/682382ef8d19f6254373d2ebff89dfcb22daf092))
* security review notes for areas 4 to 9 (H-1.2) ([#189](https://github.com/sightpress/core/issues/189)) ([2e6b706](https://github.com/sightpress/core/commit/2e6b706229b33dce3e2a9b68d07b008e50a43d95))
* upgrade notes for 0.7.0: page cache, module opt-in, page editors, refused vulnerable packages (Q-5) ([#203](https://github.com/sightpress/core/issues/203)) ([b701fdf](https://github.com/sightpress/core/commit/b701fdf832ea784e35dd4ae41fd43ec7e7f1c2de))

## [0.6.0](https://github.com/sightpress/core/compare/0.5.0...0.6.0) (2026-12-05)


### Features

* a Privacy Policy made from what the site keeps, with a review when it changes, and the record of processing (GD-5) ([#140](https://github.com/sightpress/core/issues/140)) ([9088679](https://github.com/sightpress/core/commit/90886796ccb342012a116ce5c8020c7276d9c42f))
* a site with one language shows nothing about languages (I-10) ([#150](https://github.com/sightpress/core/issues/150)) ([22160c7](https://github.com/sightpress/core/commit/22160c7589ef26199fb3b222ce8437a97ce0eba5))
* accept theme-interface 0.4 and leave out samples of blocks core doesn't have yet (TI-0.4) ([#141](https://github.com/sightpress/core/issues/141)) ([1ed4d1f](https://github.com/sightpress/core/commit/1ed4d1fc3fe0b670dc2ca5d7c1857a42525872c4))
* check the provider facts, declare how transfers are protected, and remove Vonage ([#136](https://github.com/sightpress/core/issues/136)) ([9deb615](https://github.com/sightpress/core/commit/9deb615e6e932cd1e282cfb81c9c4587da30306a))
* dates, times and numbers in the reader's format locale, and money in its own currency's format (I-9) ([#149](https://github.com/sightpress/core/issues/149)) ([0291891](https://github.com/sightpress/core/commit/0291891719eba8b910ae7d86e24e8e027276ef02))
* delete an account, erase it after the waiting time, and erase again after a restored backup (GD-4) ([#139](https://github.com/sightpress/core/issues/139)) ([32562c2](https://github.com/sightpress/core/commit/32562c21f468a22d5cfbc2e4afa4e0ac3fbd63c7))
* delete personal data after the site's retention, and choose it on Settings → Privacy (GD-2) ([#133](https://github.com/sightpress/core/issues/133)) ([7168666](https://github.com/sightpress/core/commit/7168666fb1d633cfe15eb9bde3c3c7548427b0b7))
* French, German and Italian, with their regions, starter pages and glossaries (I-7) ([#148](https://github.com/sightpress/core/issues/148)) ([e34198d](https://github.com/sightpress/core/commit/e34198d5af68b23f5fc456e3971a037091c00666))
* hero, buttons in a row, contact details and social links (BL-5) ([#143](https://github.com/sightpress/core/issues/143)) ([915e117](https://github.com/sightpress/core/commit/915e11711e7e69eeb0f97fb9134636182b8f379a))
* interface text in a file per language and one per region, and translations:check (I-5) ([#146](https://github.com/sightpress/core/issues/146)) ([21dc544](https://github.com/sightpress/core/commit/21dc54492d6924721779b2189ac558f97c95b2d4))
* keep consent with the text agreed to, say what forms are for, and ask for an age when the site wants it (GD-7) ([#138](https://github.com/sightpress/core/issues/138)) ([a325690](https://github.com/sightpress/core/commit/a3256906f45347f825f505b9d90058c7a1584a33))
* no third parties, no cookies for visitors who only read, and theme checks for remote files (GD-6) ([#137](https://github.com/sightpress/core/issues/137)) ([006254f](https://github.com/sightpress/core/commit/006254f1f46c93a6ffc5d359283ade6a49d8b74b))
* personal data inventory, privacy module and outgoing request allow-list (GD-1) ([#132](https://github.com/sightpress/core/issues/132)) ([5fb2b31](https://github.com/sightpress/core/commit/5fb2b31bfcbc06581716c89a6b8220b859035a69))
* placeholders in text, with an Insert detail menu (BL-6) ([#145](https://github.com/sightpress/core/issues/145)) ([af81052](https://github.com/sightpress/core/commit/af8105293b7b416c5f2f4a8a51f95b7e0b0383c4))
* quote, list, callout, accordion, FAQ, divider and space blocks (BL-3) ([#142](https://github.com/sightpress/core/issues/142)) ([a0f365d](https://github.com/sightpress/core/commit/a0f365dbe7b076aff82802110ee7f0e38646d1f1))
* regions of English, Portuguese and Spanish (I-6) ([#147](https://github.com/sightpress/core/issues/147)) ([1399d6c](https://github.com/sightpress/core/commit/1399d6c0b981077de016f626454d557ce020d1d3))
* require module-interface 0.6 and collect privacy, placeholder and code language registrations (MI-0.6) ([#130](https://github.com/sightpress/core/issues/130)) ([904856e](https://github.com/sightpress/core/commit/904856e6715ae309023806421d3a9360a065e21e))
* shared sessions — database by default, Redis and files as options (H-9) ([#129](https://github.com/sightpress/core/issues/129)) ([4745a6b](https://github.com/sightpress/core/commit/4745a6b4650312bb310ffc49e39b07b4ad767da5))
* the code block, with language tabs, highlighting and a copy button (BL-4) ([#144](https://github.com/sightpress/core/issues/144)) ([ce86363](https://github.com/sightpress/core/commit/ce86363c77db51e0a57a8d065b57a835d948233f))
* the table block, a real table that scrolls in its own region and is checked before publishing (BL-7.2) ([#152](https://github.com/sightpress/core/issues/152)) ([446c4f2](https://github.com/sightpress/core/commit/446c4f20926d3271af6c332d50217448cc9e1793))
* the table's grid in the block view, buttons for rows and columns, and rows paired in older versions (BL-7.3) ([#153](https://github.com/sightpress/core/issues/153)) ([e4691e0](https://github.com/sightpress/core/commit/e4691e0020d0e27ad4dd5c091a89c4adbca05b20))
* the table's stored shape, inline rich text for its cells, and no saving of a cut-off page form (BL-7.1) ([#151](https://github.com/sightpress/core/issues/151)) ([a9818e2](https://github.com/sightpress/core/commit/a9818e246512b0cd1378e49b907e9bf19513bbd4))
* Your data, downloads of a person's data and site:user:export (GD-3) ([#134](https://github.com/sightpress/core/issues/134)) ([02a09cb](https://github.com/sightpress/core/commit/02a09cb6b7130b271da34688da1ad6b41f48af36))


### Bug fixes

* after adding a mobile number from My account, stay on the phone page and say so ([#156](https://github.com/sightpress/core/issues/156)) ([af6aa7d](https://github.com/sightpress/core/commit/af6aa7d4b3c1f59bbd5ab728f496c15c6a031e73))
* erase accounts on sites where a module was never on, and add the 0.6 crawl and journeys (Q-1, Q-2) ([#155](https://github.com/sightpress/core/issues/155)) ([8f5e118](https://github.com/sightpress/core/commit/8f5e118d2bdbb58cbbb5972a4ac1f6a959e4b67a))
* update the assistant's help index from the documentation ([#127](https://github.com/sightpress/core/issues/127)) ([6daeb43](https://github.com/sightpress/core/commit/6daeb4375119f811c58d1071a53684a44e574ba2))


### Documentation

* privacy model and module-interface 0.6 contract ADRs (GD-0) ([#128](https://github.com/sightpress/core/issues/128)) ([821ee89](https://github.com/sightpress/core/commit/821ee89274e37f22d6d50837f10614d561c9d748))

## [0.5.0](https://github.com/sightpress/core/compare/0.4.0...0.5.0) (2026-11-27)


### Features

* add the embed, page list and sign language video blocks (BL-2) ([#123](https://github.com/sightpress/core/issues/123)) ([a3cb42a](https://github.com/sightpress/core/commit/a3cb42aedb1108e557e30b9ba2db8814b78114ab))
* add the optional text message (SMS) module with Twilio and Vonage (N-2) ([#117](https://github.com/sightpress/core/issues/117)) ([ccd1015](https://github.com/sightpress/core/commit/ccd1015ae379c230e5aa05563fd01ae8ae71ccaa))
* add the Roles screen and site:role commands for custom roles (X-4) ([#114](https://github.com/sightpress/core/issues/114)) ([a56ad94](https://github.com/sightpress/core/commit/a56ad9432447bceea3fd1fde8efd932c29972da5))
* add the tenant domain and email policies (X-5) ([#115](https://github.com/sightpress/core/issues/115)) ([bbee37b](https://github.com/sightpress/core/commit/bbee37ba60f6dff12a85c4514749af0871e658b6))
* ask for a code by text before important changes (two-step confirmation) (N-6) ([#121](https://github.com/sightpress/core/issues/121)) ([375363a](https://github.com/sightpress/core/commit/375363a207fff184ee1a7801b22c1c1bdf0a38e0))
* finish external module discovery: unavailable modules, discovery cache, module SEO (X-1) ([#113](https://github.com/sightpress/core/issues/113)) ([22655ec](https://github.com/sightpress/core/commit/22655eccbc85c997f06faa95de0ffc6ca06f8b5e))
* let editors choose each block's style, alignment, background, width, spacing and form layout (BL-1) ([#122](https://github.com/sightpress/core/issues/122)) ([b456313](https://github.com/sightpress/core/commit/b456313deba5a3e7725d36c409dcd92a55f92a94))
* let people add a confirmed mobile number and choose text messages (N-3) ([#118](https://github.com/sightpress/core/issues/118)) ([fa04f55](https://github.com/sightpress/core/commit/fa04f55606625b2c14948b0125dd4135e40a0d5b))
* let people at the organisation's domains register on members-only sites (X-7) ([#116](https://github.com/sightpress/core/issues/116)) ([a3d74cd](https://github.com/sightpress/core/commit/a3d74cd59671327591941dbfe0aaaef437b9965b))
* require module-interface 0.5 and implement its contracts (MI-0.5) ([#112](https://github.com/sightpress/core/issues/112)) ([f99c427](https://github.com/sightpress/core/commit/f99c427ae9f235ddda9fa520b9d1b6e9911c594a))
* send notifications by text to people who chose them, with an outbox (N-4) ([#119](https://github.com/sightpress/core/issues/119)) ([cb6b1c3](https://github.com/sightpress/core/commit/cb6b1c37bcfa250d38969db6bfcd86eb7f84cf2d))
* sign in and reset the password with a confirmed mobile number (N-5) ([#120](https://github.com/sightpress/core/issues/120)) ([9a40188](https://github.com/sightpress/core/commit/9a40188beb00fc83d9efb1252adb4150528534de))


### Bug fixes

* start module packages off on sites made before they were installed, and add the M4 crawl and journeys (Q-1, Q-2) ([beafa13](https://github.com/sightpress/core/commit/beafa137455c45dc935d557e779120710071b12f))
* update the assistant's help index from the documentation ([#108](https://github.com/sightpress/core/issues/108)) ([6c5c605](https://github.com/sightpress/core/commit/6c5c60563c50fe9350cefe61f13bfcb3e8d7f92d))


### Documentation

* accept ADRs 0045-0056 (M3) ([#109](https://github.com/sightpress/core/issues/109)) ([560035a](https://github.com/sightpress/core/commit/560035a4062cf71ade27e1407d3c5c72aee3f50b))
* accept the M4 ADRs (0057–0073) and list 0066–0073 in the index ([#125](https://github.com/sightpress/core/issues/125)) ([449695f](https://github.com/sightpress/core/commit/449695f139a01a164b4f83211c49b6450ccd54d0))
* module contract audit and module-interface 0.5 decisions (X-2) ([#111](https://github.com/sightpress/core/issues/111)) ([a184cee](https://github.com/sightpress/core/commit/a184cee5d7ca1168992874d70c25953461fe3106))

## [0.4.0](https://github.com/sightpress/core/compare/0.3.0...0.4.0) (2026-11-24)


### Features

* add captions per language, checked WebVTT files, and transcripts the assistant can tidy without changing the words (M-4) ([#104](https://github.com/sightpress/core/issues/104)) ([acdc193](https://github.com/sightpress/core/commit/acdc19300e6ba064fe4ad8816048bf3e7c13fa18))
* add the Appearance screen to choose the site's theme and change its colours, and theme:publish-assets for its previews (T-2) ([#95](https://github.com/sightpress/core/issues/95)) ([e2dc9b2](https://github.com/sightpress/core/commit/e2dc9b258da4909de5c0eaca363a76fb459a995e))
* add theme:preview, a static, offline preview page of a theme made from theme-interface's sample page (T-5) ([#89](https://github.com/sightpress/core/issues/89)) ([88a678c](https://github.com/sightpress/core/commit/88a678c380ad17ad583603e6aeda38fa88183055))
* deliver public files through a CDN and protect private ones with short-lived signed addresses (M-2) ([#99](https://github.com/sightpress/core/issues/99)) ([c5fdad7](https://github.com/sightpress/core/commit/c5fdad76402838ba4538ac191980db578b58e32f))
* find the themes installed with Composer, check them, and let each site use its own, with theme:list, theme:validate, site:theme:apply and cache:clear (T-1) ([#94](https://github.com/sightpress/core/issues/94)) ([94da8ad](https://github.com/sightpress/core/commit/94da8ad87356a56c2f10255613ea2f933f70eaeb))
* import files of any size from the command line with the same safety checks (M-6) ([#100](https://github.com/sightpress/core/issues/100)) ([08f5427](https://github.com/sightpress/core/commit/08f5427ae8b007b91fba50fd7e7a9940793b1ec4))
* let a site keep its files in S3-compatible storage, move them there safely, and remove them when purged (M-1) ([#98](https://github.com/sightpress/core/issues/98)) ([ba1ae33](https://github.com/sightpress/core/commit/ba1ae336d6b6c14597b1930139651cba8e60b362))
* let each site have its own upload limits, find the web server's real limit, and tell admins about refused uploads (M-5b) ([#97](https://github.com/sightpress/core/issues/97)) ([4d23223](https://github.com/sightpress/core/commit/4d23223885c12b85372b54fcbdc4495c1863cf2b))
* let editors use the landing, sidebar and full-width layouts, list a section's pages beside a sidebar page, and say which pages lose their layout before a theme change (T-3) ([#96](https://github.com/sightpress/core/issues/96)) ([4172ba9](https://github.com/sightpress/core/commit/4172ba917aef16ab8e74784981c6d30ec5f21535))
* send large files straight from the browser to the site's bucket, with a safe fallback (M-8) ([#103](https://github.com/sightpress/core/issues/103)) ([257da70](https://github.com/sightpress/core/commit/257da7002ae944fb689945cb6e0a46418c9d6349))
* send large files to the media library in parts, with pause, resume and recovery (M-7) ([#102](https://github.com/sightpress/core/issues/102)) ([795f86c](https://github.com/sightpress/core/commit/795f86ceeb8b4eca7059edc9f46f39eda335572f))
* set up a site's cloud bucket, upload rules and CDN at AWS or Cloudflare (M-3) ([#101](https://github.com/sightpress/core/issues/101)) ([6134f35](https://github.com/sightpress/core/commit/6134f35cd040aeea2fe9ee2c9dfdf287bef4ecf4))
* take the default theme from the sightpress/theme-default package and keep no theme files in core (T-0) ([#93](https://github.com/sightpress/core/issues/93)) ([a7aa7ce](https://github.com/sightpress/core/commit/a7aa7ce2a5c29212a19f9d4fd80412423d188369))

## [0.3.0](https://github.com/sightpress/core/compare/0.2.0...0.3.0) (2026-11-19)


### Features

* add an Analytics screen with accessible charts, tables and CSV downloads, and a Last 7 days dashboard box (AN-3) ([#79](https://github.com/sightpress/core/issues/79)) ([3873a95](https://github.com/sightpress/core/commit/3873a9526afc938110f4b3e418b5d5145dd7598a))
* add the AI assistant screen, an Ask the assistant panel on the dashboard and page editor, and Suggest buttons for the summary and search fields (A-3) ([#81](https://github.com/sightpress/core/issues/81)) ([e841c9d](https://github.com/sightpress/core/commit/e841c9db52c61424c26a73a5c5a63d424d28a539))
* add the assistant's drafting tasks (summary, search title and description, rewrite, draft a page, explain a check, alt text) with checked answers, and alt text that needs a person to check it (A-4) ([#82](https://github.com/sightpress/core/issues/82)) ([7e90f0f](https://github.com/sightpress/core/commit/7e90f0f6616dde984caa5528f5898287d393d101))
* add the optional AI assistant module with Anthropic, OpenAI, Mistral and OpenAI-compatible services, encrypted keys, a monthly budget and site:assistant commands (A-2) ([#80](https://github.com/sightpress/core/issues/80)) ([5f3af42](https://github.com/sightpress/core/commit/5f3af42b165df4e443e8988a4b77c6ea46e9c540))
* answer questions about SightPress from a help index of the documentation, pointing only to screens the person can use (A-5) ([#83](https://github.com/sightpress/core/issues/83)) ([e6c554e](https://github.com/sightpress/core/commit/e6c554e02ea1cba6549c79b62c06179e72f7227c))
* count visits, pages, sources, searches and bots on the server without cookies or personal data, with site:analytics commands (AN-1) ([#77](https://github.com/sightpress/core/issues/77)) ([aba2814](https://github.com/sightpress/core/commit/aba28140ec66a5f7047f2585df498b92b6958c77))
* draw accessible charts on the server as SVG, with a summary in words, a key and the data as a table (AN-2) ([#78](https://github.com/sightpress/core/issues/78)) ([7eb9240](https://github.com/sightpress/core/commit/7eb9240b7b050ac72290701a47ae58019cb98a1e))
* give the demo content translations, a members-only page, a page in the trash and a redirect, and crawl and walk through every M2 feature (Q-1, Q-2) ([#86](https://github.com/sightpress/core/issues/86)) ([18e1590](https://github.com/sightpress/core/commit/18e1590e7d732dc56c1514619ee5b75373179a9a))
* let the assistant draft a translation that keeps the page's blocks and links, marked until a person checks it (A-6) ([#84](https://github.com/sightpress/core/issues/84)) ([7daaefd](https://github.com/sightpress/core/commit/7daaefd9e41c022f0febf1a98427c2f8910e73e5))
* show the largest file that can be uploaded, warn admins about server settings that stop uploads, and explain a request that is too large (M-5) ([#75](https://github.com/sightpress/core/issues/75)) ([932a059](https://github.com/sightpress/core/commit/932a0595bc2fcf16d343ae9622ff5d99d639e3be))


### Documentation

* accept the M2 decision records and mark the reviewed pt-PT and es texts (Q-5) ([#85](https://github.com/sightpress/core/issues/85)) ([9b7260e](https://github.com/sightpress/core/commit/9b7260e336f0bce363bdc7f99bb72a0991dd9cf0))

## [0.2.0](https://github.com/sightpress/core/compare/0.1.0...0.2.0) (2026-11-19)


### Features

* change your password, email address and admin preferences on My account (U-3) ([#70](https://github.com/sightpress/core/issues/70)) ([ce3f588](https://github.com/sightpress/core/commit/ce3f588b61cf8f61c05c248f2d0a9ca9804be37e))
* copy, archive, trash and move pages, with redirects that keep old addresses working (P-1) ([#63](https://github.com/sightpress/core/issues/63)) ([2546d6f](https://github.com/sightpress/core/commit/2546d6fda932a533780c2612d2ef3a43d61cd3e1))
* give menu entries their text in every language, members-only entries and links that follow moved pages (MN-1) ([#69](https://github.com/sightpress/core/issues/69)) ([844cef0](https://github.com/sightpress/core/commit/844cef04b0bfd9c45c0308914d0cdcb41fd2b9dd))
* index the site's published pages for site search, kept up to date as pages and media change, with site:search commands (SR-1) ([#72](https://github.com/sightpress/core/issues/72)) ([734e683](https://github.com/sightpress/core/commit/734e6837ca7cb857612d9c8edef5854c9d901c1a))
* let admins choose a site's languages and translate pages as drafts of their own (I-1) ([#58](https://github.com/sightpress/core/issues/58)) ([dad846a](https://github.com/sightpress/core/commit/dad846a2511a688fee61fee6b5a7d32f774f49ff))
* let admins turn optional features on or off per site, keeping their data, on a Features screen and with site:module commands (F-2) ([#71](https://github.com/sightpress/core/issues/71)) ([506d355](https://github.com/sightpress/core/commit/506d355033354498e219a4c8b14ed1033bc9a911))
* let people create their own account, confirmed with an emailed code, when the site allows it (U-1) ([#67](https://github.com/sightpress/core/issues/67)) ([5939980](https://github.com/sightpress/core/commit/593998039e75d8886b3c67436c6aed58277657d3))
* make a whole site or single pages readable by signed-in members only, with sign-in and back (U-2) ([#68](https://github.com/sightpress/core/issues/68)) ([0a9f562](https://github.com/sightpress/core/commit/0a9f562993702c64822f3bee87ffa65c9d04f38d))
* publish and unpublish pages at a set time with one schedule:run that other modules add jobs to (P-3) ([#66](https://github.com/sightpress/core/issues/66)) ([04bf60b](https://github.com/sightpress/core/commit/04bf60bac79cc2db7dddb116b4a1d9ef5766b608))
* put a search form on every page and show the results with marked extracts, in every language (SR-2) ([#73](https://github.com/sightpress/core/issues/73)) ([33b6d5a](https://github.com/sightpress/core/commit/33b6d5a44066974fd3ee67d2920a81cca5902e0a))
* require module-interface 0.4 and record search, dashboard and assistant registrations (MI-0.4) ([#56](https://github.com/sightpress/core/issues/56)) ([c83fffe](https://github.com/sightpress/core/commit/c83fffe6d7954344e909f2d094ea201d268300ec))
* route every language with fallbacks, reciprocal hreflang and a sitemap per language (I-2) ([#59](https://github.com/sightpress/core/issues/59)) ([168a2a4](https://github.com/sightpress/core/commit/168a2a4c3ffc55d09168a2b67caf0e5ab7b36e4e))
* show the older versions of a page per language, compare them word by word and restore one without publishing (P-2) ([#65](https://github.com/sightpress/core/issues/65)) ([a87a2e4](https://github.com/sightpress/core/commit/a87a2e4c83d8ba3ff5784f5aeca08f526559fd15))
* translate the admin panel, site texts and emails, starting with European Portuguese and Spanish (I-3) ([#60](https://github.com/sightpress/core/issues/60)) ([c817ffc](https://github.com/sightpress/core/commit/c817ffc11e33fe9f8ba9936aab5f415fe1bae738))
* write the starter pages in every language of a new site, and as drafts for a language added later (I-4) ([#61](https://github.com/sightpress/core/issues/61)) ([812bf61](https://github.com/sightpress/core/commit/812bf610ee6797bdd1e5d7d47d6697e95b1b66e6))


### Documentation

* add a code of conduct and a contributing guide ([#74](https://github.com/sightpress/core/issues/74)) ([c40ad07](https://github.com/sightpress/core/commit/c40ad07b5817233ca0583f55c05cb862b3707621))
* record the pt-PT and es catalogue review before 0.2.0 ([#62](https://github.com/sightpress/core/issues/62)) ([14f9dfd](https://github.com/sightpress/core/commit/14f9dfd92e30af0c18bc4b83bde93ae613b5aa2f))

## 0.1.0 (2026-11-17)


### Features

* add content blocks with schema checks, sanitised rich text and five core types (C-4.2) ([#31](https://github.com/sightpress/core/issues/31)) ([8364828](https://github.com/sightpress/core/commit/8364828f172c3ed1f6b344dd30b40d948a53d47c))
* add gallery, video, audio, file download and contact form blocks (C-4.3) ([#32](https://github.com/sightpress/core/issues/32)) ([3b12079](https://github.com/sightpress/core/commit/3b120794a3ac50ad899f427cef520231e0710fa5))
* add My account with avatars, time zones and languages (C-3.6) ([#36](https://github.com/sightpress/core/issues/36)) ([2e2998a](https://github.com/sightpress/core/commit/2e2998ada866779470dbf106fe6a5842b3c20f68))
* add security headers, sessions, CSRF checks and rate limits (C-1.2) ([#14](https://github.com/sightpress/core/issues/14)) ([f987c18](https://github.com/sightpress/core/commit/f987c183cfaffc54a454440aa5565026deaa67cb))
* add the admin media library with announced upload progress (C-5.3) ([#39](https://github.com/sightpress/core/issues/39)) ([a57c883](https://github.com/sightpress/core/commit/a57c883a81ce7ef41ef3e629a61641041d86896d))
* add the admin shell with permission-driven navigation and a dashboard (C-7.1) ([#35](https://github.com/sightpress/core/issues/35)) ([fd89846](https://github.com/sightpress/core/commit/fd89846cc328babdd91af9e90489a548801f3c6b))
* add the default theme with design tokens, layouts and accessible partials (C-6.1) ([#26](https://github.com/sightpress/core/issues/26)) ([897d652](https://github.com/sightpress/core/commit/897d652fe128f6a7def7de64a65b201ce90a5cc0))
* add the main and footer menus, breadcrumbs and the menu editor (C-6.3) ([#41](https://github.com/sightpress/core/issues/41)) ([490322b](https://github.com/sightpress/core/commit/490322b8fe6d8df237023fd19ce84842034ed434))
* add the page list and the page editor with its block editor, search & AI fields and workflow buttons (C-7.2) ([#47](https://github.com/sightpress/core/issues/47)) ([debe3ce](https://github.com/sightpress/core/commit/debe3ce6867adea9263d3c5a98d1e2258a1b8bfd))
* add the page tree with translations, addresses and revisions (C-4.1) ([#30](https://github.com/sightpress/core/issues/30)) ([8de9ffb](https://github.com/sightpress/core/commit/8de9ffba6f70a0e929a1f7e33480e59051b301c1))
* add the site settings and branding screens, with the owner's profile, search console codes and IndexNow (C-7.3) ([#48](https://github.com/sightpress/core/issues/48)) ([95534c9](https://github.com/sightpress/core/commit/95534c95d333a19b3016d138c6207b9acf7e3cc4))
* add users, roles and the sign-up guardrail as core modules (C-3.1) ([#20](https://github.com/sightpress/core/issues/20)) ([ceb4b9b](https://github.com/sightpress/core/commit/ceb4b9ba18fd01be5c17764fe2358f0cc14463cc))
* ask guided questions in console commands, starting with site:create ([#52](https://github.com/sightpress/core/issues/52)) ([96eaa3d](https://github.com/sightpress/core/commit/96eaa3d20c5f8d726746ba8e76fb6cbcf11dc3dd))
* boot the kernel from the tenant config, with accessible error pages (C-1.1) ([#12](https://github.com/sightpress/core/issues/12)) ([fffe2cf](https://github.com/sightpress/core/commit/fffe2cf5c318cb35d4739184a6df4520dee578f2))
* build accessible forms with server-side validation (C-1.4) ([#16](https://github.com/sightpress/core/issues/16)) ([404d707](https://github.com/sightpress/core/commit/404d7075d610d73a5e637adfcbbc41c3717082f6))
* check pages for accessibility and search problems before they are published (C-4.5) ([#34](https://github.com/sightpress/core/issues/34)) ([154d6f5](https://github.com/sightpress/core/commit/154d6f5a80c1abcdaea396b086d50a1c63f51a97))
* check theme contrast and base font size with theme:validate (C-6.5) ([#27](https://github.com/sightpress/core/issues/27)) ([56bc694](https://github.com/sightpress/core/commit/56bc69498c723f59998b4d6db6eee180466748a7))
* crawl a demo site for accessibility, search engines and AI readers as every role (C-8.1) ([#50](https://github.com/sightpress/core/issues/50)) ([a1a7644](https://github.com/sightpress/core/commit/a1a7644067e61c7654f130136c12f9bb509655e5))
* create sites from the console and manage their status (C-2.3) ([#23](https://github.com/sightpress/core/issues/23)) ([f73f91e](https://github.com/sightpress/core/commit/f73f91e936361b20965282053b34a601b6b32b12))
* decide access with an authorizer, page voter and admin door (C-3.2) ([#21](https://github.com/sightpress/core/issues/21)) ([ce22d22](https://github.com/sightpress/core/commit/ce22d22c591c0bf54fc1f92de6460162e73e371a))
* give every new site published starter pages and menus (C-6.4) ([#42](https://github.com/sightpress/core/issues/42)) ([3887e48](https://github.com/sightpress/core/commit/3887e48d3f8175694b3d81bcf340f5d386c9ccf0))
* give every public page its search engine title, description, canonical address and graph, plus sitemap.xml and robots.txt (C-6.7) ([#44](https://github.com/sightpress/core/issues/44)) ([82788f1](https://github.com/sightpress/core/commit/82788f1f957ef6a10ffe1164ddc2ddd437a5271f))
* give every site a logo, icon set, share image and brand tags in the head (C-6.6) ([#43](https://github.com/sightpress/core/issues/43)) ([1c76eff](https://github.com/sightpress/core/commit/1c76eff9560376b7d458d1d26a022c8c6d18ac61))
* give every site a password policy its admin can change, shown in the password hints (C-3.8) ([#53](https://github.com/sightpress/core/issues/53)) ([f7e1dfe](https://github.com/sightpress/core/commit/f7e1dfe733cac7d875c6f4aef84018a6fee59821))
* invite people by email with a role, and let them set up their account (C-3.4) ([#37](https://github.com/sightpress/core/issues/37)) ([e6b7f6d](https://github.com/sightpress/core/commit/e6b7f6d2267fbcb9adae37a6e7adff6c6d0ebb49))
* keep the tenant's sites in a validated registry file with encrypted DSNs (C-2.1) ([#18](https://github.com/sightpress/core/issues/18)) ([9e870d6](https://github.com/sightpress/core/commit/9e870d6707775f44386f228277028d8562a752cd))
* list, sort and manage the people of a site in the admin (C-3.5) ([#38](https://github.com/sightpress/core/issues/38)) ([f7891a4](https://github.com/sightpress/core/commit/f7891a46d213ac168e4257a83d2ddb0e9bf13463))
* load modules and boot the kernel only through them (C-1.5) ([#13](https://github.com/sightpress/core/issues/13)) ([5e06e3f](https://github.com/sightpress/core/commit/5e06e3faffff594cb4cf36a1d6b96127b4f3c29e))
* move a disabled site to another database (C-2.4) ([#24](https://github.com/sightpress/core/issues/24)) ([f8f5bd1](https://github.com/sightpress/core/commit/f8f5bd11b5da6a9de28d3bb4492e7abdda95a4f3))
* move pages through review and publishing, and ask editors to review (C-4.4) ([#33](https://github.com/sightpress/core/issues/33)) ([e5f45c8](https://github.com/sightpress/core/commit/e5f45c8c947b33cf881504aead03dedb27a204a2))
* offer every public page to AI readers as Markdown and in llms.txt, with an AI crawler policy (C-6.8) ([#45](https://github.com/sightpress/core/issues/45)) ([98c9845](https://github.com/sightpress/core/commit/98c9845369a2abec11830e50da7c4d996082d2e5))
* record who changed what in an append-only audit log, with filters and CSV export (C-7.4) ([#49](https://github.com/sightpress/core/issues/49)) ([1a3b75a](https://github.com/sightpress/core/commit/1a3b75a6d1732b74655255847627de1b50625514))
* render templates with a theme-aware loader and core's helpers (C-1.3) ([#15](https://github.com/sightpress/core/issues/15)) ([1017933](https://github.com/sightpress/core/commit/10179338a61863cf62c6284ded38d8aea70ffcc0))
* resolve the site from the host and give each site its own container (C-2.2) ([#19](https://github.com/sightpress/core/issues/19)) ([266eeb3](https://github.com/sightpress/core/commit/266eeb36b01e9df313ecd4d7fe2c61548e74b9f1))
* send six-digit codes instead of links for password reset, invitations and the first admin (C-3.7) ([#46](https://github.com/sightpress/core/issues/46)) ([9265d40](https://github.com/sightpress/core/commit/9265d409ea6687c1e07f9ac80f14a45dcc05d938))
* serve each site's media with caching, ranges and access checks (C-5.2) ([#29](https://github.com/sightpress/core/issues/29)) ([1bad923](https://github.com/sightpress/core/commit/1bad923646e040348a148303807ef6c38c0633f8))
* serve the public site with the home page at / and pages at their address (C-6.2) ([#40](https://github.com/sightpress/core/issues/40)) ([5e2d817](https://github.com/sightpress/core/commit/5e2d817628f9eacfbbdb06f05c5dd724b58aafee))
* sign in and out, keep me signed in and reset passwords (C-3.3) ([#22](https://github.com/sightpress/core/issues/22)) ([492f1b7](https://github.com/sightpress/core/commit/492f1b71cf09f354abda75a64d985d1cd906b328))
* store each site's media and check, clean and dedupe uploads (C-5.1) ([#28](https://github.com/sightpress/core/issues/28)) ([5f27224](https://github.com/sightpress/core/commit/5f27224c8a9930a670202c3e84ca9dc85e8b8d6e))


### Documentation

* accept ADR-0014, permissions say whether sign-up roles may hold them (MI-0.2) ([#11](https://github.com/sightpress/core/issues/11)) ([873775e](https://github.com/sightpress/core/commit/873775e239a2479b4f8dd4895071a205ff0a4198))
* accept ADRs 0001-0013; tenant registry as a config file (S-5) ([#10](https://github.com/sightpress/core/issues/10)) ([92f9a42](https://github.com/sightpress/core/commit/92f9a4209820d226549a3216bed69a3f1ed214b5))
* accept ADRs 0015-0022 (M1) ([#54](https://github.com/sightpress/core/issues/54)) ([974a6f2](https://github.com/sightpress/core/commit/974a6f2c14dfc2dd6d548fd4c9d2a6ff0de1c6bf))
* add the ADR template and ADRs 0001-0013 (S-5) ([#2](https://github.com/sightpress/core/issues/2)) ([ecdfcc8](https://github.com/sightpress/core/commit/ecdfcc87c036937d4d75768e8ee0d56f7bd80a53))
* align ADR-0009 with module-interface 0.1 (S-7) ([#4](https://github.com/sightpress/core/issues/4)) ([ed1e349](https://github.com/sightpress/core/commit/ed1e3493fce9b97c3309f7eb6e247912d9b5cb39))
