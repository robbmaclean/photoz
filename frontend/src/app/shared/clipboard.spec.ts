import { copyText } from './clipboard';

describe('copyText', () => {
  afterEach(() => vi.unstubAllGlobals());

  it('writes plain text', async () => {
    const writeText = vi.fn().mockResolvedValue(undefined);
    expect(await copyText('1234', { clipboard: { writeText } } as unknown as Navigator)).toBe(true);
    expect(writeText).toHaveBeenCalledWith('1234');
  });

  it('hands a pending link to ClipboardItem synchronously (Safari keeps the user gesture)', async () => {
    const items: unknown[] = [];
    vi.stubGlobal(
      'ClipboardItem',
      class {
        constructor(readonly data: Record<string, Promise<Blob>>) {
          items.push(data);
        }
      },
    );
    const write = vi.fn().mockResolvedValue(undefined);
    const writeText = vi.fn();

    expect(await copyText(Promise.resolve('https://x.test/share'), { clipboard: { write, writeText } } as unknown as Navigator)).toBe(true);

    expect(write).toHaveBeenCalledOnce();
    const blob = await (items[0] as Record<string, Promise<Blob>>)['text/plain'];
    expect(await blob.text()).toBe('https://x.test/share');
    expect(writeText).not.toHaveBeenCalled();
  });

  it('reports failures instead of claiming success', async () => {
    const writeText = vi.fn().mockRejectedValue(new DOMException('denied', 'NotAllowedError'));
    expect(await copyText('x', { clipboard: { writeText } } as unknown as Navigator)).toBe(false);
    expect(await copyText(Promise.reject(new Error('offline')), { clipboard: { writeText: vi.fn() } } as unknown as Navigator)).toBe(false);
    expect(await copyText('x', {} as Navigator)).toBe(false);
  });
});