import { readVersion } from './app';

describe('readVersion', () => {
  const docWith = (content: string | null) => {
    const doc = document.implementation.createHTMLDocument('');
    if (content !== null) {
      const meta = doc.createElement('meta');
      meta.name = 'photoz-version';
      meta.content = content;
      doc.head.append(meta);
    }
    return doc;
  };

  it('prefixes numeric versions with "v"', () => {
    expect(readVersion(docWith('1.4.2 (abc1234)'))).toBe('v1.4.2 (abc1234)');
    expect(readVersion(docWith('1.5.0-my-branch.2 (abc1234)'))).toBe('v1.5.0-my-branch.2 (abc1234)');
  });

  it('shows non-numeric markers as-is and falls back to "dev"', () => {
    expect(readVersion(docWith('local'))).toBe('local');
    expect(readVersion(docWith(''))).toBe('dev');
    expect(readVersion(docWith(null))).toBe('dev');
  });
});
