/**
 * 외부 링크로 써도 안전한 URL만 돌려준다. 절대 http/https 가 아니면 null.
 *
 * `new URL` 만으로는 부족하다. `http:foo` 처럼 슬래시가 없는 값도 파싱은 되지만
 * 브라우저 href 에서는 현재 페이지 기준 상대 경로가 될 수 있어서 형식을 먼저 확인한다.
 */
export function toSafeExternalUrl(value: unknown): string | null {
  if (typeof value !== 'string') return null;

  const trimmed = value.trim();
  if (!/^https?:\/\//i.test(trimmed)) return null;

  try {
    return new URL(trimmed).href;
  } catch {
    return null;
  }
}
