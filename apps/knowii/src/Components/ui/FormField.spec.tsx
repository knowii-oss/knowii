import { describe, expect, it } from 'vitest';
import { render, screen } from '@testing-library/react';
import { FormField } from './FormField';
import { PasswordInput } from './PasswordInput';
import { Textarea } from './Textarea';
import { TextInput } from './TextInput';

describe('FormField', () => {
  it('names the field, and says nothing of an error without one', () => {
    render(
      <FormField id="email" label="Email">
        {(field) => <TextInput {...field} />}
      </FormField>,
    );

    const input = screen.getByRole('textbox', { name: 'Email' });
    expect(input).toHaveAttribute('id', 'email');
    expect(input).not.toHaveAttribute('aria-invalid');
    expect(input).not.toHaveAttribute('aria-describedby');
    expect(screen.queryByRole('alert')).toBeNull();
  });

  it.each<[string, (field: object) => React.ReactNode]>([
    ['a text', (field) => <TextInput {...field} />],
    ['a password', (field) => <PasswordInput {...field} />],
    ['a long text', (field) => <Textarea {...field} />],
  ])('%s with an error is invalid, with the hint and then the error as its description', (_name, control) => {
    render(
      <FormField id="field" label="Field" hint="A hint." error="Refused.">
        {control}
      </FormField>,
    );

    const input = screen.getByLabelText('Field');
    expect(input).toBeInvalid();
    expect(input).toHaveAttribute('aria-describedby', 'field-hint field-error');
    expect(input).toHaveAccessibleDescription('A hint. Refused.');
    expect(screen.getByRole('alert')).toHaveTextContent('Refused.');
  });

  it('keeps the hint as the description of a valid field', () => {
    render(
      <FormField label="Name" hint="Shown to the members.">
        {(field) => <TextInput {...field} />}
      </FormField>,
    );

    expect(screen.getByLabelText('Name')).toHaveAccessibleDescription('Shown to the members.');
    expect(screen.getByLabelText('Name')).toBeValid();
  });

  it('gives each field its own ids when the page gives none', () => {
    render(
      <>
        <FormField label="One" error="First.">
          {(field) => <TextInput {...field} />}
        </FormField>
        <FormField label="Two" error="Second.">
          {(field) => <TextInput {...field} />}
        </FormField>
      </>,
    );

    expect(screen.getByLabelText('One')).toHaveAccessibleDescription('First.');
    expect(screen.getByLabelText('Two')).toHaveAccessibleDescription('Second.');
  });

  it('takes an empty hint and an empty error as none', () => {
    render(
      <FormField label="Name" hint="" error="">
        {(field) => <TextInput {...field} />}
      </FormField>,
    );

    expect(screen.getByLabelText('Name')).not.toHaveAttribute('aria-describedby');
    expect(screen.getByLabelText('Name')).toBeValid();
  });
});
