<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>{{ $title }}</title>
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="description" content="{{ $description }}">
    <link rel="canonical" href="{{ $url }}">
    {{-- link previews (Facebook, Messenger, WhatsApp, LinkedIn, Slack, ...) --}}
    <meta property="og:type" content="article">
    <meta property="og:site_name" content="{{ $site }}">
    <meta property="og:title" content="{{ $title }}">
    <meta property="og:description" content="{{ $description }}">
    {{-- this address (not the app's page): Facebook re-reads the og:url page, and only this one has the tags --}}
    <meta property="og:url" content="{{ $url }}">
    <meta property="og:image" content="{{ $image }}">
    <meta property="og:image:alt" content="{{ $imageAlt }}">
    <meta name="twitter:card" content="summary_large_image">
    <meta name="twitter:image" content="{{ $image }}">
    <meta name="twitter:title" content="{{ $title }}">
    <meta name="twitter:description" content="{{ $description }}">
</head>
<body style="font-family: Verdana, Geneva, Tahoma, sans-serif; color: #1b2a4a; padding: 24px;">
    <p><a href="{{ $target }}">{{ $title }}</a></p>
    <p>{{ $description }}</p>
</body>
</html>
