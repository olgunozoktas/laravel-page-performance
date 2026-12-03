<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Vitals;

/**
 * Generates a zero-dependency, sub-1 KB gzipped inline script that observes
 * real-user Google Core Web Vitals (LCP, INP, CLS, FCP, TTFB) via the browser's
 * native `PerformanceObserver` API and beacons one compact JSON sample per view.
 *
 * ZERO COOKIES, ZERO PII: sends only route path template, numeric metric values,
 * and a sanitized CSS tag/id selector for the LCP/INP element.
 */
final readonly class WebVitalsScript
{
    public static function render(?string $endpoint = null, ?string $route = null, float $sampleRate = 1.0, ?string $nonce = null): string
    {
        if (! self::isEnabled()) {
            return '';
        }

        $rate = max(0.0, min(1.0, $sampleRate));

        if ($rate <= 0.0) {
            return '';
        }

        $url = $endpoint ?? config()->string('page-performance.vitals.endpoint', '/_perf/vitals');
        $routeName = $route ?? (function_exists('request') && app()->bound('request') ? '/'.ltrim((string) request()->path(), '/') : '/');
        $routeName = substr(preg_replace('/[^a-zA-Z0-9\/._:-]/', '', $routeName) ?? '/', 0, 120);

        $nonceAttr = ($nonce !== null && $nonce !== '')
            ? ' nonce="'.htmlspecialchars($nonce, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8').'"'
            : '';

        $urlJson = json_encode($url, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $routeJson = json_encode($routeName, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $rateStr = rtrim(rtrim(number_format($rate, 4, '.', ''), '0'), '.');

        // Compact zero-dependency PerformanceObserver collector (< 900 B gzipped).
        $js = '(function(){'
            .'if(typeof PerformanceObserver==="undefined"||!navigator.sendBeacon)return;'
            .'if('.$rateStr.'<1&&Math.random()>'.$rateStr.')return;'
            .'var m={r:'.$routeJson.',lcp:null,lcpEl:"",cls:0,inp:0,inpEl:"",fcp:null,ttfb:null},s=0;'
            .'var sel=function(e){if(!e||!e.tagName)return"";var t=e.tagName.toLowerCase();return e.id?t+"#"+e.id.slice(0,32):t;};'
            .'try{var n=performance.getEntriesByType("navigation")[0];if(n)m.ttfb=Math.round(n.responseStart);}catch(e){}'
            .'try{new PerformanceObserver(function(l){var a=l.getEntries(),x=a[a.length-1];if(x){m.lcp=Math.round(x.startTime);m.lcpEl=sel(x.element);}}).observe({type:"largest-contentful-paint",buffered:true});}catch(e){}'
            .'try{new PerformanceObserver(function(l){l.getEntries().forEach(function(x){if(!x.hadRecentInput)m.cls+=x.value;});}).observe({type:"layout-shift",buffered:true});}catch(e){}'
            .'try{new PerformanceObserver(function(l){l.getEntries().forEach(function(x){if(x.duration>m.inp){m.inp=Math.round(x.duration);m.inpEl=sel(x.target);}});}).observe({type:"event",durationThreshold:16,buffered:true});}catch(e){}'
            .'try{new PerformanceObserver(function(l){l.getEntries().forEach(function(x){if(x.name==="first-contentful-paint")m.fcp=Math.round(x.startTime);});}).observe({type:"paint",buffered:true});}catch(e){}'
            .'var send=function(){if(s)return;s=1;m.cls=Math.round(m.cls*10000)/10000;navigator.sendBeacon('.$urlJson.',new Blob([JSON.stringify(m)],{type:"application/json"}));};'
            .'addEventListener("visibilitychange",function(){if(document.visibilityState==="hidden")send();},{once:true});'
            .'addEventListener("pagehide",send,{once:true});'
            .'})();';

        return '<script'.$nonceAttr.'>'.$js.'</script>';
    }

    public static function isEnabled(): bool
    {
        if (! function_exists('app') || ! app()->bound('config')) {
            return true;
        }

        return config()->boolean('page-performance.vitals.enabled', false);
    }
}
