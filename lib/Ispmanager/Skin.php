<?php

declare(strict_types=1);

namespace SslPlugin\Ispmanager;

/**
 * The plugin's pages inside a dark ISPmanager theme.
 *
 * ISPmanager shows a plugin page in a frame of the same address, so the page can look at the panel around its frame:
 * when that is dark, the page takes its dark colours and the panel's own background. The panel changes its theme
 * without loading its pages again, so an open page looks again every moment. In a light theme nothing changes.
 */
final class Skin
{
    /** Style and script for the page's head or top; safe to print as it is */
    public static function dark(): string
    {
        return '<style>'
            . 'html[data-sp-dark]{color-scheme:dark}'
            . 'html[data-sp-dark] body{background:transparent;color:#e6e8ec}'
            . 'html[data-sp-dark] .sp{--sp-accent:#3b74e6;--sp-accent-ink:#8fb4ff;--sp-accent-soft:#1c2a47;--sp-on-accent:#fff;'
            . '--sp-page:#14171c;--sp-card:#1d2128;--sp-text:#e6e8ec;--sp-muted:#252a32;--sp-muted-text:#a3a9b4;--sp-border:#333944;'
            . '--sp-border-strong:#4a5160;--sp-success:#3fb773;--sp-success-soft:#15301f;--sp-success-ink:#8fe0b0;--sp-warning:#e0a13c;'
            . '--sp-warning-soft:#3a2c12;--sp-warning-ink:#f2cf8e;--sp-danger:#e5605b;--sp-danger-soft:#3b1b1a;--sp-danger-ink:#f5aaa7;'
            . '--sp-info:#4ea3df;--sp-info-soft:#152b3d;--sp-info-ink:#a5d2f3;color:#e6e8ec}'
            . 'html[data-sp-dark] .sp-brand--product{color:#fff}'
            // a hosting provider's own logo is made for a light page: it gets a light plate
            . 'html[data-sp-dark] .sp-brand:not(.sp-brand--product) img{background:#fff;padding:6px 10px;border-radius:6px}'
            . 'html[data-sp-dark] .sp a:not(.sp-btn){color:var(--sp-accent-ink)}'
            . '</style>'
            // the panel may write a colour in any notation (rgb, color(srgb ...), oklch): one painted pixel tells what it is
            . '<script>(function(){var p=document.createElement("canvas");p.width=p.height=1;p=p.getContext("2d",{willReadFrequently:true});'
            . 'function rgba(c){p.clearRect(0,0,1,1);p.fillStyle="#fff";p.fillStyle=c;p.fillRect(0,0,1,1);return p.getImageData(0,0,1,1).data;}'
            . 'function look(){try{var f=window.frameElement;if(!f){return;}var w=window.parent,e=f.parentElement,h=document.documentElement;'
            . 'while(e&&e.nodeType===1){var c=w.getComputedStyle(e).backgroundColor,m=rgba(c);if(m[3]>127){'
            . 'if(0.2126*m[0]+0.7152*m[1]+0.0722*m[2]<110){h.setAttribute("data-sp-dark","1");h.style.background=c;}'
            . 'else{h.removeAttribute("data-sp-dark");h.style.background="";}'
            . 'return;}e=e.parentElement;}}catch(x){}}look();setInterval(look,1500);})();</script>';
    }
}
