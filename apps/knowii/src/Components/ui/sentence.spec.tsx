import { describe, expect, it } from 'vitest';
import { render, screen } from '@testing-library/react';
import { Button } from './Button';
import { sentence } from './sentence';

describe('sentence', () => {
  it('gives its own direction to each text of a member, and to nothing else', () => {
    const { container } = render(<p>{sentence`${'נועה'} now owns "${'حديقة'}".`}</p>);

    expect(container).toHaveTextContent('נועה now owns "حديقة".');
    expect([...container.querySelectorAll('[dir]')].map((element) => [element.getAttribute('dir'), element.textContent])).toEqual([
      ['auto', 'נועה'],
      ['auto', 'حديقة'],
    ]);
  });

  it('is one element, so a flex container keeps its spaces, and the name of a control keeps its words', () => {
    render(<Button>{sentence`Block ${'Ada'}`}</Button>);

    expect(screen.getByRole('button', { name: 'Block Ada' }).childNodes).toHaveLength(1);
  });
});
