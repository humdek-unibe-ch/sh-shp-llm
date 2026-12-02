/**
 * Structure of a CMS prompt: the blocks it is wrapped in when sent, the full template and the
 * placeholders of the author text. Loads `structure` (README §5.2); answers are kept in a
 * module-level cache so switching away from the Structure tab and back does not reload. The hub
 * clears the cache whenever a prompt is saved (clearStructureCache()).
 *
 * @module components/promptsHub/PromptStructureView
 */
import React, { useEffect, useState } from 'react';
import { Alert, Badge, Button, ButtonGroup, Spinner, Table } from 'react-bootstrap';
import { PromptEditor } from '../prompts/PromptEditor';
import { promptsHubApi } from './promptsHubApi';
import type {
  PromptLayerKind,
  PromptPlaceholder,
  PromptPlaceholderSource,
  PromptStructure,
  PromptStructureBlock,
} from './promptsHubTypes';

interface PromptStructureViewProps {
  promptKey: string;
  onOpenPrompt: (key: string) => void;
}

type ViewMode = 'blocks' | 'full';

/** Last successful structure answer per prompt key (tab switches must not refetch). */
const structureCache = new Map<string, PromptStructure>();

/** Forget every cached structure; called when a prompt is saved, restored or reloaded. */
export function clearStructureCache(): void {
  structureCache.clear();
}

const KIND_LABEL: Record<PromptLayerKind, string> = {
  built_in: 'Built-in',
  author: 'Author',
  setting: 'Setting',
  runtime: 'Runtime',
};

const SOURCE_LABEL: Record<PromptPlaceholderSource, string> = {
  form_field: 'Form field',
  url_param: 'URL parameter',
  global: 'Global value',
  data_config: 'data_config',
  unmapped: 'Not mapped',
};

/** The text of a failed request. */
function messageOf(error: unknown): string {
  return error instanceof Error && error.message !== '' ? error.message : 'The request failed.';
}

/** Kind badge: the author block of the opened prompt is "Your prompt". */
function kindBadge(block: PromptStructureBlock): string {
  if (block.kind === 'author' && block.isThisPrompt) {
    return 'Your prompt';
  }
  return KIND_LABEL[block.kind];
}

/** Two-digit index for the block heading. */
function indexLabel(index: number): string {
  return String(index).padStart(2, '0');
}

/** Meta line under the heading: reason, content note, or the settings list. */
function blockMeta(block: PromptStructureBlock): string | null {
  if (block.reason) {
    return block.reason;
  }
  if (block.contentNote) {
    return block.contentNote;
  }
  if (block.settings.length > 0) {
    return `Settings: ${block.settings.join(', ')}`;
  }
  return null;
}

/** Placeholder table under the author block of the opened prompt. */
const PlaceholderTable: React.FC<{ placeholders: PromptPlaceholder[] }> = ({ placeholders }) => {
  if (placeholders.length === 0) {
    return null;
  }
  const unmapped = placeholders.filter((item) => item.source === 'unmapped');
  return (
    <div className="mt-2">
      {unmapped.length > 0 && (
        <Alert variant="warning" className="small py-2">
          {unmapped.length} placeholder{unmapped.length === 1 ? '' : 's'} will be sent as raw text
        </Alert>
      )}
      <Table size="sm" bordered className="mb-0 llm-structure-placeholders">
        <thead>
          <tr>
            <th>Placeholder</th>
            <th>Source</th>
            <th>Detail</th>
          </tr>
        </thead>
        <tbody>
          {placeholders.map((item) => (
            <tr key={item.name} className={item.source === 'unmapped' ? 'text-danger' : undefined}>
              <td><code>{`{{${item.name}}}`}</code></td>
              <td>
                {item.source === 'unmapped' && (
                  <i className="fas fa-exclamation-triangle mr-1" aria-hidden="true"></i>
                )}
                {SOURCE_LABEL[item.source]}
              </td>
              <td>{item.detail}</td>
            </tr>
          ))}
        </tbody>
      </Table>
    </div>
  );
};

/** One structure block card. */
const StructureBlockCard: React.FC<{
  block: PromptStructureBlock;
  placeholders: PromptPlaceholder[];
  onOpenPrompt: (key: string) => void;
}> = ({ block, placeholders, onOpenPrompt }) => {
  const [expanded, setExpanded] = useState(block.isThisPrompt);
  const meta = blockMeta(block);
  const classes = [
    'llm-structure-block',
    `llm-structure-kind-${block.kind}`,
    block.status === 'skipped' ? 'is-skipped' : '',
    block.status === 'conditional' ? 'is-conditional' : '',
    block.isThisPrompt ? 'is-this-prompt' : '',
  ].filter(Boolean).join(' ');

  return (
    <div className={classes}>
      <div className="d-flex align-items-start flex-wrap">
        <div className="flex-grow-1 mr-2">
          <div className="font-weight-bold llm-structure-title">
            {indexLabel(block.index)} &middot; {block.label}
            <Badge variant="secondary" className="ml-2">{kindBadge(block)}</Badge>
            {block.status === 'skipped' && <Badge variant="light" className="ml-1 border">Skipped</Badge>}
            {block.status === 'conditional' && <Badge variant="warning" className="ml-1">Conditional</Badge>}
            {block.role !== 'system' && <Badge variant="info" className="ml-1">{block.role}</Badge>}
          </div>
          {meta !== null && <div className="small text-muted mt-1">{meta}</div>}
        </div>
        {block.content !== null && (
          <Button
            variant="link"
            size="sm"
            className="p-0 text-nowrap"
            aria-expanded={expanded}
            onClick={() => setExpanded((current) => !current)}
          >
            <i className={`fas fa-chevron-${expanded ? 'up' : 'down'} mr-1`} aria-hidden="true"></i>
            {expanded ? 'Hide text' : 'Show text'}
          </Button>
        )}
      </div>
      {block.assets.length > 0 && (
        <div className="d-flex flex-wrap align-items-center mt-2 llm-structure-assets">
          <span className="small text-muted mr-2">Built-in {block.assets.length === 1 ? 'prompt' : 'prompts'}:</span>
          {block.assets.map((asset) => (
            <Button
              key={asset.promptKey}
              variant="outline-secondary"
              size="sm"
              className="mr-1 mb-1 text-monospace"
              title="Open this built-in prompt (Back returns here)"
              onClick={() => onOpenPrompt(asset.promptKey)}
            >
              <i className="fas fa-file-alt mr-1" aria-hidden="true"></i>
              {asset.assetKey}
            </Button>
          ))}
        </div>
      )}
      {expanded && block.content !== null && (
        <pre className="llm-structure-text mt-2 mb-0">{block.content}</pre>
      )}
      {block.isThisPrompt && <PlaceholderTable placeholders={placeholders} />}
    </div>
  );
};

/** Structure tab body for one CMS prompt. */
export const PromptStructureView: React.FC<PromptStructureViewProps> = ({ promptKey, onOpenPrompt }) => {
  const [structure, setStructure] = useState<PromptStructure | null>(() => structureCache.get(promptKey) ?? null);
  const [loading, setLoading] = useState(() => !structureCache.has(promptKey));
  const [error, setError] = useState<string | null>(null);
  const [viewMode, setViewMode] = useState<ViewMode>('blocks');
  /** Bumped after clearing the cache so Retry refetches. */
  const [fetchGeneration, setFetchGeneration] = useState(0);

  useEffect(() => {
    setViewMode('blocks');
    const controller = new AbortController();

    if (structureCache.has(promptKey)) {
      setStructure(structureCache.get(promptKey) ?? null);
      setLoading(false);
      setError(null);
      return () => controller.abort();
    }

    setStructure(null);
    setLoading(true);
    setError(null);

    promptsHubApi
      .structure(promptKey, controller.signal)
      .then((result) => {
        if (controller.signal.aborted) {
          return;
        }
        structureCache.set(promptKey, result);
        setStructure(result);
        setLoading(false);
      })
      .catch((failure: unknown) => {
        if (controller.signal.aborted) {
          return;
        }
        setStructure(null);
        setError(messageOf(failure));
        setLoading(false);
      });

    return () => controller.abort();
  }, [promptKey, fetchGeneration]);

  const retry = () => {
    structureCache.delete(promptKey);
    setFetchGeneration((n) => n + 1);
  };

  if (loading) {
    return (
      <div className="text-center text-muted py-4">
        <Spinner animation="border" size="sm" className="mr-2" />
        Loading structure...
      </div>
    );
  }

  if (error !== null) {
    return (
      <Alert variant="warning">
        <div className="mb-2">{error}</div>
        <Button variant="outline-secondary" size="sm" onClick={retry}>Retry</Button>
      </Alert>
    );
  }

  if (structure === null) {
    return null;
  }

  if (!structure.supported) {
    return (
      <Alert variant="light" className="border">
        {structure.unsupportedReason ?? 'This prompt is not supported in the structure view.'}
      </Alert>
    );
  }

  return (
    <div className="llm-structure-view">
      <div className="d-flex align-items-center mb-3">
        <ButtonGroup size="sm">
          <Button
            variant={viewMode === 'blocks' ? 'secondary' : 'outline-secondary'}
            onClick={() => setViewMode('blocks')}
          >
            Blocks
          </Button>
          <Button
            variant={viewMode === 'full' ? 'secondary' : 'outline-secondary'}
            onClick={() => setViewMode('full')}
          >
            Full template
          </Button>
        </ButtonGroup>
      </div>

      {viewMode === 'blocks' ? (
        <>
          <h6 className="text-muted text-uppercase small font-weight-bold">System message (sent as one message)</h6>
          {structure.systemBlocks.length === 0 ? (
            <p className="small text-muted">No system blocks.</p>
          ) : (
            structure.systemBlocks.map((block) => (
              <StructureBlockCard
                key={`system-${block.index}-${block.id}`}
                block={block}
                placeholders={structure.placeholders}
                onOpenPrompt={onOpenPrompt}
              />
            ))
          )}

          <h6 className="text-muted text-uppercase small font-weight-bold mt-3">Then</h6>
          {structure.additionalMessages.length === 0 ? (
            <p className="small text-muted mb-0">No additional messages.</p>
          ) : (
            structure.additionalMessages.map((block) => (
              <StructureBlockCard
                key={`extra-${block.index}-${block.id}`}
                block={block}
                placeholders={structure.placeholders}
                onOpenPrompt={onOpenPrompt}
              />
            ))
          )}
        </>
      ) : (
        <PromptEditor
          value={structure.fullTemplate}
          onChange={() => undefined}
          disabled
          editorMode="monaco"
          language="markdown"
          minHeight={420}
          rows={18}
          placeholder="This template is empty."
        />
      )}

      <p className="small text-muted mt-3 mb-0">
        {structure.languageNote}
        {' '}
        Runtime blocks are filled per participant; the real request of a participant is under <em>Last used</em>.
      </p>
    </div>
  );
};
