import { registerBlockType } from '@wordpress/blocks';
import { useBlockProps, InspectorControls } from '@wordpress/block-editor';
import { PanelBody, TextControl, SelectControl } from '@wordpress/components';
import { useState, useEffect } from '@wordpress/element';
import metadata from './block.json';

registerBlockType(metadata.name, {
  edit({ attributes, setAttributes }) {
    const { surveyId, displayMode, buttonText } = attributes;
    const [surveys, setSurveys] = useState(null);

    useEffect(() => {
      // Fetch available surveys for the dropdown
      fetch('/wp-json/blink/v1/surveys/')
        .then(r => r.ok ? r.json() : [])
        .then(data => setSurveys(Array.isArray(data) ? data : []))
        .catch(() => setSurveys([]));
    }, []);

    const blockProps = useBlockProps({
      style: { border: '2px dashed #6366f1', borderRadius: '12px', padding: '24px', background: '#faf5ff', textAlign: 'center' }
    });

    const surveyOptions = surveys
      ? [{ label: '— Select a survey —', value: '' }, ...surveys.map(s => ({ label: s.title, value: s.id }))]
      : [{ label: 'Loading surveys…', value: surveyId }];

    const currentSurvey = surveys?.find(s => s.id === surveyId);

    return (
      <>
        <InspectorControls>
          <PanelBody title="Survey Settings" initialOpen>
            {surveys === null ? <p style={{ fontSize: 12, color: '#888' }}>Loading surveys…</p> : (
              <SelectControl label="Survey" value={surveyId} options={surveyOptions} onChange={v => setAttributes({ surveyId: v })} />
            )}
            <SelectControl label="Display Mode" value={displayMode}
              options={[{ label: 'Inline Embed', value: 'embed' }, { label: 'Popup Button', value: 'popup' }]}
              onChange={v => setAttributes({ displayMode: v })} />
            {displayMode === 'popup' && (
              <TextControl label="Button Text" value={buttonText} onChange={v => setAttributes({ buttonText: v })} />
            )}
          </PanelBody>
        </InspectorControls>
        <div {...blockProps}>
          <div style={{ fontSize: '28px', marginBottom: '8px' }}>📋</div>
          <div style={{ fontWeight: 700, fontSize: '15px', color: '#6366f1' }}>
            {currentSurvey ? currentSurvey.title : (surveyId ? surveyId : 'Blink Survey')}
          </div>
          <div style={{ fontSize: '12px', color: '#888', marginTop: '4px' }}>
            {displayMode === 'popup' ? `Popup button: "${buttonText}"` : 'Inline embed'}
            {currentSurvey ? ` · ${currentSurvey.questions?.length || 0} questions` : ''}
          </div>
          {!surveyId && <div style={{ fontSize: '12px', color: '#f59e0b', marginTop: '8px' }}>Select a survey in the sidebar →</div>}
        </div>
      </>
    );
  },
  save() { return null; },
});
