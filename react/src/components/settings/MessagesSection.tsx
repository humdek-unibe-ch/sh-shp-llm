/**
 * Messages Section — participant-facing texts of the LLM settings (v1.12.0).
 *
 * `llm_error_message`: one text per system language, shown in every LLM chat,
 * interview, feedback and agentic chat when the LLM is unavailable.
 *
 * @module components/settings/MessagesSection
 */
import React, { useState } from 'react';

interface LanguageDef {
  id: number;
  locale: string;
  language: string;
}

interface FieldDef {
  name: string;
  label: string;
  help: string;
  value: any;
  languages?: LanguageDef[];
}

interface Props {
  getField: (name: string) => FieldDef | undefined;
  /** Error message texts by language id (saved + unsaved). */
  errorMessages: Record<string, string>;
  onChange: (name: string, value: string | Record<string, string>) => void;
  disabled?: boolean;
}

/** MessagesSection component. */
export const MessagesSection: React.FC<Props> = ({ getField, errorMessages, onChange, disabled }) => {
  const field = getField('llm_error_message');
  const languages = field?.languages ?? [];
  const [languageId, setLanguageId] = useState<string>(languages.length > 0 ? String(languages[0].id) : '');

  if (!field) return null;

  return (
    <div className="card mb-3">
      <div className="card-header">
        <h6 className="mb-0">
          <i className="fa fa-comment-slash mr-2 text-muted"></i>
          Participant Messages
        </h6>
      </div>
      <div className="card-body">
        <div className="form-group">
          <div className="d-flex align-items-center mb-1">
            <label className="small font-weight-bold mb-0 mr-2" htmlFor="llm-llm_error_message">
              {field.label}
            </label>
            <select
              className="form-control form-control-sm w-auto"
              aria-label="Language of the message"
              value={languageId}
              onChange={e => setLanguageId(e.target.value)}
            >
              {languages.map(l => (
                <option key={l.id} value={String(l.id)}>{l.language} ({l.locale})</option>
              ))}
            </select>
          </div>
          <input
            id="llm-llm_error_message"
            type="text"
            className="form-control form-control-sm"
            value={errorMessages[languageId] ?? ''}
            onChange={e => onChange('llm_error_message', { ...errorMessages, [languageId]: e.target.value })}
            disabled={disabled || languageId === ''}
          />
          {field.help && <small className="form-text text-muted">{field.help}</small>}
        </div>
      </div>
    </div>
  );
};
