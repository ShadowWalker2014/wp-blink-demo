import { registerBlockType } from '@wordpress/blocks';
import { useBlockProps, InspectorControls } from '@wordpress/block-editor';
import { PanelBody, TextControl, ToggleControl } from '@wordpress/components';
import metadata from './block.json';

registerBlockType(metadata.name, {
  edit({ attributes, setAttributes }) {
    const { channel, title, placeholder, presence } = attributes;

    const blockProps = useBlockProps({
      style: {
        border: '2px dashed #6366f1',
        borderRadius: '12px',
        padding: '24px',
        background: '#faf5ff',
        textAlign: 'center',
      },
    });

    return (
      <>
        <InspectorControls>
          <PanelBody title="Live Chat Settings" initialOpen>
            <TextControl
              label="Widget Title"
              value={title}
              onChange={(v) => setAttributes({ title: v })}
            />
            <TextControl
              label="Channel Name"
              value={channel}
              onChange={(v) => setAttributes({ channel: v })}
              help="Users on the same channel share a live message feed. E.g. 'support', 'general', 'lobby'."
            />
            <TextControl
              label="Input Placeholder"
              value={placeholder}
              onChange={(v) => setAttributes({ placeholder: v })}
            />
            <ToggleControl
              label="Show Online Count"
              checked={presence}
              onChange={(v) => setAttributes({ presence: v })}
              help="Display how many users are currently in the channel."
            />
          </PanelBody>
        </InspectorControls>

        <div {...blockProps}>
          <div style={{ fontSize: '24px', marginBottom: '8px' }}>⚡</div>
          <div style={{ fontWeight: 700, fontSize: '15px', color: '#6366f1' }}>
            {title || 'Live Chat'}
          </div>
          <div style={{ fontSize: '13px', color: '#555', marginTop: '6px' }}>
            Channel: <code>{channel || 'public'}</code>
          </div>
          <div style={{ fontSize: '12px', color: '#999', marginTop: '4px', fontStyle: 'italic' }}>
            Real-time WebSocket · {presence ? 'Presence on' : 'Presence off'}
          </div>
        </div>
      </>
    );
  },
  save() { return null; },
});
