'use client';

import { createElement, Fragment, type ReactNode } from 'react';

// 외부 API가 준 HTML을 innerHTML로 넣지 않고, 허용 목록을 통과한 노드만 React 요소로 다시 만든다.
// 문자열로 되돌려 재파싱하는 단계가 없으므로 mXSS가 끼어들 틈이 없다.

const ALLOWED_TAGS = new Set([
    'p', 'br', 'hr', 'div', 'span',
    'strong', 'b', 'em', 'i', 'u', 's', 'del', 'sub', 'sup', 'small', 'mark',
    'h1', 'h2', 'h3', 'h4', 'h5', 'h6',
    'ul', 'ol', 'li', 'dl', 'dt', 'dd',
    'blockquote', 'pre', 'code',
    'table', 'caption', 'thead', 'tbody', 'tfoot', 'tr', 'th', 'td',
    'a', 'img',
]);

// 내용까지 통째로 버리는 태그. 그 밖의 미허용 태그(font, center 등)는 껍데기만 벗기고 내용은 남긴다.
const DROPPED_TAGS = new Set([
    'script', 'style', 'template', 'noscript', 'head', 'title', 'meta', 'link', 'base',
    'iframe', 'frame', 'frameset', 'noframes', 'object', 'embed', 'applet', 'noembed', 'xmp', 'plaintext',
    'audio', 'video', 'source', 'track', 'canvas', 'map', 'area',
    'input', 'button', 'select', 'option', 'optgroup', 'textarea', 'datalist',
]);

const TABLE_STRUCTURE_TAGS = new Set(['table', 'thead', 'tbody', 'tfoot', 'tr']);
const HTML_NAMESPACE = 'http://www.w3.org/1999/xhtml';

// new URL은 브라우저와 같은 규칙으로 정규화하므로 "java\nscript:" 같은 우회도 프로토콜 검사에 걸린다.
// base를 주지 않아 상대 경로는 예외로 떨어져 거부된다.
function safeUrl(raw: string | null, protocols: readonly string[]): string | undefined {
    if (!raw) return undefined;
    try {
        const url = new URL(raw.trim());
        return protocols.includes(url.protocol) ? url.href : undefined;
    } catch {
        return undefined;
    }
}

function safeSpan(raw: string | null): number | undefined {
    return raw && /^[1-9]\d{0,2}$/.test(raw.trim()) ? Number(raw) : undefined;
}

function safeProps(el: Element, tag: string): Record<string, unknown> {
    switch (tag) {
        case 'a': {
            const href = safeUrl(el.getAttribute('href'), ['http:', 'https:', 'mailto:', 'tel:']);
            return href ? { href, target: '_blank', rel: 'noopener noreferrer nofollow' } : {};
        }
        case 'img':
            return {
                src: safeUrl(el.getAttribute('src'), ['http:', 'https:']),
                alt: el.getAttribute('alt') ?? '',
                loading: 'lazy',
                referrerPolicy: 'no-referrer',
            };
        case 'th':
        case 'td':
            return {
                colSpan: safeSpan(el.getAttribute('colspan')),
                rowSpan: safeSpan(el.getAttribute('rowspan')),
            };
        default:
            return {};
    }
}

function convertChildren(parent: ParentNode & Node, parentTag: string): ReactNode[] {
    const nodes: ReactNode[] = [];

    parent.childNodes.forEach((node, index) => {
        if (node.nodeType === Node.TEXT_NODE) {
            // 표 구조 안의 공백 텍스트는 의미가 없고 React의 DOM 중첩 경고만 부른다.
            if (TABLE_STRUCTURE_TAGS.has(parentTag) && !node.textContent?.trim()) return;
            nodes.push(node.textContent);
            return;
        }
        if (node.nodeType !== Node.ELEMENT_NODE) return;

        const el = node as Element;
        const tag = el.localName;

        // svg/math 안쪽은 파싱 규칙이 달라 허용 목록과 이름이 같아도 믿지 않는다.
        if (el.namespaceURI !== HTML_NAMESPACE || DROPPED_TAGS.has(tag)) return;

        if (!ALLOWED_TAGS.has(tag)) {
            // Fragment로 감싸야 벗겨낸 자식의 key가 형제의 key와 겹치지 않는다.
            nodes.push(createElement(Fragment, { key: index }, ...convertChildren(el, parentTag)));
            return;
        }
        if (tag === 'img' && !safeUrl(el.getAttribute('src'), ['http:', 'https:'])) return;

        nodes.push(createElement(tag, { key: index, ...safeProps(el, tag) }, ...convertChildren(el, tag)));
    });

    return nodes;
}

export default function SafeHtml({ html }: { html: string }) {
    // 이 컴포넌트는 클라이언트 fetch 이후에만 그려진다. DOMParser가 없으면 아무것도 내보내지 않는다.
    if (typeof DOMParser === 'undefined') return null;

    // DOMParser 문서는 스크립트가 꺼져 있어 파싱 중에 이미지 로드나 코드 실행이 일어나지 않는다.
    const { body } = new DOMParser().parseFromString(html, 'text/html');
    return <div>{convertChildren(body, 'div')}</div>;
}
