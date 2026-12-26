import { useId, useState } from 'react';
import { Plus, X } from 'lucide-react';
import { Button } from '@/components/Button';

export interface StringListInputProps {
  label: string;
  items: string[];
  onChange: (next: string[]) => void;
  placeholder: string;
  addLabel: string;
  required?: boolean;
  error?: string;
  chipVariant?: 'neutral' | 'danger';
  maxItems?: number;
}

export function StringListInput({
  label,
  items,
  onChange,
  placeholder,
  addLabel,
  required = false,
  error,
  chipVariant = 'neutral',
  maxItems = 30,
}: StringListInputProps) {
  const inputId = useId();
  const [draft, setDraft] = useState('');

  const addItem = () => {
    const trimmed = draft.trim();
    if (!trimmed) return;
    if (items.length >= maxItems) return;
    const exists = items.some(
      (existing) => existing.toLowerCase() === trimmed.toLowerCase(),
    );
    if (!exists) {
      onChange([...items, trimmed]);
    }
    setDraft('');
  };

  const removeItem = (index: number) => {
    onChange(items.filter((_, i) => i !== index));
  };

  const chipClasses =
    chipVariant === 'danger'
      ? 'bg-red-100 text-red-900 border-red-300 dark:bg-red-950/70 dark:text-red-200 dark:border-red-800'
      : 'bg-slate-100 text-slate-800 border-slate-300 dark:bg-slate-800 dark:text-slate-200 dark:border-slate-700';

  return (
    <div className="space-y-1.5">
      <label
        htmlFor={inputId}
        className="block text-sm font-medium text-slate-800 dark:text-slate-200"
      >
        {label}
        {required && (
          <span className="ms-1 text-red-600 dark:text-red-400" aria-hidden="true">
            *
          </span>
        )}
      </label>

      <div className="flex gap-2">
        <input
          id={inputId}
          type="text"
          value={draft}
          onChange={(e) => setDraft(e.target.value)}
          onKeyDown={(e) => {
            if (e.key === 'Enter') {
              e.preventDefault();
              addItem();
            }
          }}
          placeholder={placeholder}
          maxLength={255}
          aria-invalid={error ? 'true' : 'false'}
          className={[
            'block min-h-[44px] flex-1 rounded-lg border bg-white px-3.5 py-2 text-sm text-slate-900 placeholder:text-slate-400 focus:border-clinical-600 focus:ring-2 focus:ring-clinical-600/20 focus:outline-none dark:bg-slate-900 dark:text-slate-100 dark:placeholder:text-slate-500',
            error
              ? 'border-red-500 dark:border-red-500'
              : 'border-slate-300 dark:border-slate-700',
          ].join(' ')}
        />
        <Button
          type="button"
          variant="secondary"
          onClick={addItem}
          disabled={!draft.trim() || items.length >= maxItems}
          leftIcon={<Plus className="h-4 w-4" aria-hidden="true" />}
        >
          {addLabel}
        </Button>
      </div>

      {items.length > 0 && (
        <ul className="flex flex-wrap gap-1.5 pt-1" aria-label={label}>
          {items.map((item, index) => (
            <li
              key={`${item}-${index}`}
              className={`inline-flex items-center gap-1 rounded-full border px-2.5 py-0.5 text-xs font-medium ${chipClasses}`}
            >
              <span dir="auto">{item}</span>
              <button
                type="button"
                onClick={() => removeItem(index)}
                aria-label={`Remove ${item}`}
                className="rounded-full p-0.5 hover:bg-black/10 dark:hover:bg-white/10"
              >
                <X className="h-3 w-3" aria-hidden="true" />
              </button>
            </li>
          ))}
        </ul>
      )}

      {error && (
        <p role="alert" className="text-xs font-medium text-red-700 dark:text-red-400">
          {error}
        </p>
      )}
    </div>
  );
}
