import { registerBlockType } from '@wordpress/blocks';
import { useBlockProps, InspectorControls } from '@wordpress/block-editor';
import { PanelBody, TextControl } from '@wordpress/components';
import metadata from './block.json';

registerBlockType(metadata.name, {
  edit({ attributes, setAttributes }) {
    const { channel, title } = attributes;

    const blockProps = useBlockProps({
      style: {
        border: '2px dashed #6366f1',
        borderRadius: '12px',
        padding: '32px 24px',
        background: '#faf5ff',
        textAlign: 'center',
      },
    });

    return (
      <>
        <InspectorControls>
          <PanelBody title="Whiteboard Settings" initialOpen>
            <TextControl
              label="Widget Title"
              value={title}
              onChange={(v) => setAttributes({ title: v })}
            />
            <TextControl
              label="Channel Name"
              value={channel}
              onChange={(v) => setAttributes({ channel: v })}
              help="Users on the same channel share a live whiteboard. Use a unique name per board."
            />
          </PanelBody>
        </InspectorControls>

        <div {...blockProps}>
          <div style={{ fontSize: '32px', marginBottom: '10px' }}>✏️</div>
          <div style={{ fontWeight: 700, fontSize: '16px', color: '#6366f1' }}>
            {title || 'Collaborative Whiteboard'}
          </div>
          <div style={{ fontSize: '13px', color: '#666', marginTop: '6px' }}>
            Channel: <code>{channel || 'whiteboard'}</code>
          </div>
          <div style={{ fontSize: '12px', color: '#999', marginTop: '4px', fontStyle: 'italic' }}>
            Real-time drawing · Multiple users · Synchronized canvas
          </div>
        </div>
      </>
    );
  },
  save() { return null; },
});
