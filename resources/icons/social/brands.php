<?php

/**
 * The brand icons core ships for the social links block: SVG shapes from Bootstrap Icons 1.13.2 (MIT, see LICENSE),
 * unchanged, and each brand's own colour with the page it comes from and the day it was checked. They were checked
 * against Simple Icons 16.39.0 (LinkedIn: 13.0.0, the last with it), which names those pages, not on the pages
 * themselves. Check them again once a year (release checklist): brands change their colours.
 *
 * @return array<string, array{label: string, hosts: list<string>, colour: string, source: string, checked: string}>
 */

declare(strict_types=1);

return [
    'behance' => ['label' => 'Behance', 'hosts' => ['behance.net'], 'colour' => '#1769ff', 'source' => 'https://www.behance.net', 'checked' => '2026-11-30'],
    'bluesky' => ['label' => 'Bluesky', 'hosts' => ['bsky.app', 'bsky.social'], 'colour' => '#1185fe', 'source' => 'https://bsky.social/about/blog/press-faq', 'checked' => '2026-11-30'],
    'discord' => ['label' => 'Discord', 'hosts' => ['discord.com', 'discord.gg'], 'colour' => '#5865f2', 'source' => 'https://discord.com/branding', 'checked' => '2026-11-30'],
    'dribbble' => ['label' => 'Dribbble', 'hosts' => ['dribbble.com'], 'colour' => '#ea4c89', 'source' => 'https://dribbble.com/branding', 'checked' => '2026-11-30'],
    'facebook' => ['label' => 'Facebook', 'hosts' => ['facebook.com', 'fb.com'], 'colour' => '#0866ff', 'source' => 'https://about.meta.com/brand/resources/facebook/logo', 'checked' => '2026-11-30'],
    'github' => ['label' => 'GitHub', 'hosts' => ['github.com'], 'colour' => '#181717', 'source' => 'https://github.com/logos', 'checked' => '2026-11-30'],
    'gitlab' => ['label' => 'GitLab', 'hosts' => ['gitlab.com'], 'colour' => '#fc6d26', 'source' => 'https://about.gitlab.com/press/press-kit/', 'checked' => '2026-11-30'],
    'instagram' => ['label' => 'Instagram', 'hosts' => ['instagram.com'], 'colour' => '#ff0069', 'source' => 'https://about.meta.com/brand/resources/instagram', 'checked' => '2026-11-30'],
    'linkedin' => ['label' => 'LinkedIn', 'hosts' => ['linkedin.com'], 'colour' => '#0a66c2', 'source' => 'https://brand.linkedin.com', 'checked' => '2026-11-30'],
    'mastodon' => ['label' => 'Mastodon', 'hosts' => ['mastodon.social', 'mastodon.online', 'mstdn.social', 'fosstodon.org'], 'colour' => '#6364ff', 'source' => 'https://github.com/mastodon/mastodon/blob/7ccf7a73f1c47a8c03712c39f7c591e837cf6d08/app/javascript/images/logo-symbol-icon.svg', 'checked' => '2026-11-30'],
    'medium' => ['label' => 'Medium', 'hosts' => ['medium.com'], 'colour' => '#000000', 'source' => 'https://medium.design/logos-and-brand-guidelines-f1a01a733592', 'checked' => '2026-11-30'],
    'pinterest' => ['label' => 'Pinterest', 'hosts' => ['pinterest.com', 'pinterest.co.uk'], 'colour' => '#bd081c', 'source' => 'https://business.pinterest.com/en/brand-guidelines', 'checked' => '2026-11-30'],
    'reddit' => ['label' => 'Reddit', 'hosts' => ['reddit.com'], 'colour' => '#ff4500', 'source' => 'https://www.redditinc.com/brand', 'checked' => '2026-11-30'],
    'signal' => ['label' => 'Signal', 'hosts' => ['signal.me', 'signal.group'], 'colour' => '#3b45fd', 'source' => 'https://signal.org/brand', 'checked' => '2026-11-30'],
    'snapchat' => ['label' => 'Snapchat', 'hosts' => ['snapchat.com'], 'colour' => '#fffc00', 'source' => 'https://www.snapchat.com/brand-guidelines', 'checked' => '2026-11-30'],
    'spotify' => ['label' => 'Spotify', 'hosts' => ['spotify.com'], 'colour' => '#1ed760', 'source' => 'https://developer.spotify.com/documentation/general/design-and-branding/#using-our-logo', 'checked' => '2026-11-30'],
    'strava' => ['label' => 'Strava', 'hosts' => ['strava.com'], 'colour' => '#fc4c02', 'source' => 'https://itunes.apple.com/us/app/strava-running-and-cycling-gps/id426826309', 'checked' => '2026-11-30'],
    'substack' => ['label' => 'Substack', 'hosts' => ['substack.com'], 'colour' => '#ff6719', 'source' => 'https://on.substack.com', 'checked' => '2026-11-30'],
    'telegram' => ['label' => 'Telegram', 'hosts' => ['t.me', 'telegram.me'], 'colour' => '#26a5e4', 'source' => 'https://telegram.org/tour/screenshots', 'checked' => '2026-11-30'],
    'threads' => ['label' => 'Threads', 'hosts' => ['threads.net', 'threads.com'], 'colour' => '#000000', 'source' => 'https://www.meta.com/brand/resources/instagram/threads', 'checked' => '2026-11-30'],
    'tiktok' => ['label' => 'TikTok', 'hosts' => ['tiktok.com'], 'colour' => '#000000', 'source' => 'https://tiktok.com', 'checked' => '2026-11-30'],
    'twitch' => ['label' => 'Twitch', 'hosts' => ['twitch.tv'], 'colour' => '#9146ff', 'source' => 'https://brand.twitch.tv', 'checked' => '2026-11-30'],
    'vimeo' => ['label' => 'Vimeo', 'hosts' => ['vimeo.com'], 'colour' => '#1ab7ea', 'source' => 'https://press.vimeo.com/brand-guidelines', 'checked' => '2026-11-30'],
    'whatsapp' => ['label' => 'WhatsApp', 'hosts' => ['whatsapp.com', 'wa.me'], 'colour' => '#25d366', 'source' => 'https://about.meta.com/brand/resources/whatsapp/whatsapp-brand', 'checked' => '2026-11-30'],
    'x' => ['label' => 'X', 'hosts' => ['x.com', 'twitter.com'], 'colour' => '#000000', 'source' => 'https://x.com', 'checked' => '2026-11-30'],
    'youtube' => ['label' => 'YouTube', 'hosts' => ['youtube.com', 'youtu.be'], 'colour' => '#ff0000', 'source' => 'https://www.youtube.com/howyoutubeworks/resources/brand-resources/#logos-icons-and-colors', 'checked' => '2026-11-30'],
];
