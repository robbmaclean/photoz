/**
 * Copies text to the clipboard. `text` may be a promise (e.g. a share link that still has to be
 * requested from the server): it is handed to the clipboard synchronously, inside the click, through
 * ClipboardItem, because Safari refuses clipboard writes that start after an await.
 * Resolves true only when the clipboard write actually succeeded.
 */
export async function copyText(text: string | Promise<string>, nav: Navigator = navigator): Promise<boolean> {
  const clipboard = nav.clipboard;
  if (!clipboard) {
    return false;
  }
  const ClipboardItemCtor = (globalThis as { ClipboardItem?: typeof ClipboardItem }).ClipboardItem;
  if (typeof text !== 'string' && ClipboardItemCtor && typeof clipboard.write === 'function') {
    try {
      const blob = text.then((value) => new Blob([value], { type: 'text/plain' }));
      await clipboard.write([new ClipboardItemCtor({ 'text/plain': blob })]);
      return true;
    } catch {
      // Fall back to writeText below (e.g. browsers without promise support in ClipboardItem).
    }
  }
  try {
    await clipboard.writeText(await text);
    return true;
  } catch {
    return false;
  }
}