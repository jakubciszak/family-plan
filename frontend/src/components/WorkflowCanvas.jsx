import React, { useEffect, useId, useMemo, useRef, useState } from 'react';
import { ReactFlow, ReactFlowProvider, Background, Controls, Handle, MarkerType, Position, useReactFlow } from '@xyflow/react';
import '@xyflow/react/dist/style.css';

const kinds = ['schedule', 'event', 'segment', 'sms', 'push', 'end'];
const isStart = (kind) => kind === 'schedule' || kind === 'event';
const ports = (kind) => kind === 'end' ? [] : kind === 'segment' ? ['yes', 'no'] : ['next'];
const edgeId = ({ from, port }) => from + ':' + port;
const defaults = (kind, catalog) => ({
    schedule: '17:00', event: catalog.events[0], segment: 'streak_at_risk', sms: '', push: '', end: '',
})[kind];

function Block({ data, selected }) {
    const { block, tr, detail, traced, disabled, openSettings } = data;
    const outputs = ports(block.kind);
    return (
        <div onDoubleClick={(event) => { event.stopPropagation(); openSettings(); }} className={'workflow-block workflow-block--' + block.kind + (selected ? ' workflow-block--selected' : '') + (traced ? ' workflow-block--traced' : '')}>
            {!isStart(block.kind) && <Handle type="target" id="in" position={Position.Left} />}
            <button type="button" className="workflow-block-menu nodrag nopan"
                aria-label={tr('editBlock') + ': ' + tr('blocks.' + block.kind)}
                aria-haspopup="dialog" disabled={disabled}
                onClick={(event) => { event.stopPropagation(); openSettings(); }}
                onDoubleClick={(event) => event.stopPropagation()}>⋯</button>
            <div className="workflow-block-type">{tr('blocks.' + block.kind)}</div>
            <strong>{detail}</strong>
            <div className="workflow-block-ports">
                {outputs.map((port, i) => <div key={port}>
                    {tr('ports.' + port)}
                    <Handle type="source" id={port} position={Position.Right} style={{ top: outputs.length === 2 ? 65 + i * 22 : 66 }} />
                </div>)}
            </div>
        </div>
    );
}

const nodeTypes = { workflow: Block };
const markerEnd = { type: MarkerType.ArrowClosed, width: 18, height: 18 };
const paletteMime = 'application/x-family-plan-workflow';

function SettingsModal({ title, onClose, closeLabel, children, disabled }) {
    const dialog = useRef(null);
    const heading = useId();
    useEffect(() => {
        const element = dialog.current;
        element.showModal();
        return () => { if (element.open) element.close(); };
    }, []);

    return <dialog ref={dialog} className="workflow-inspector" aria-labelledby={heading}
        onCancel={(event) => { event.preventDefault(); onClose(); }}
        onClick={(event) => { if (event.target === event.currentTarget) onClose(); }}
        onKeyDown={(event) => {
            // Fields edit the draft; Enter in a field must not implicitly save or publish it.
            if (event.key === 'Enter' && event.target instanceof HTMLInputElement) event.preventDefault();
        }}>
        <div className="workflow-modal-inner">
            <header><h2 id={heading}>{title}</h2><button type="button" aria-label={closeLabel} onClick={onClose}>×</button></header>
            <fieldset disabled={disabled}>{children}</fieldset>
            <footer><button type="button" onClick={onClose}>{closeLabel}</button></footer>
        </div>
    </dialog>;
}

function Canvas({ graph, onChange, catalog, tr, disabled, preview }) {
    const surface = useRef(null);
    const workspace = useRef(null);
    const [fullscreen, setFullscreen] = useState(false);
    const [dialogOpen, setDialogOpen] = useState(false);
    const exitFullscreen = () => {
        if (document.fullscreenElement === workspace.current) document.exitFullscreen().catch(() => {});
        setFullscreen(false);
    };
    const enterFullscreen = () => {
        setFullscreen(true);
        // Keep the focus canvas usable in mobile browsers or embedded pages without Fullscreen API.
        if (document.fullscreenEnabled && workspace.current.requestFullscreen) {
            workspace.current.requestFullscreen().catch(() => {});
        }
    };
    useEffect(() => {
        const syncNativeExit = () => { if (!document.fullscreenElement) setFullscreen(false); };
        document.addEventListener('fullscreenchange', syncNativeExit);
        return () => document.removeEventListener('fullscreenchange', syncNativeExit);
    }, []);
    useEffect(() => {
        if (!fullscreen) return;
        const oldOverflow = document.body.style.overflow;
        document.body.style.overflow = 'hidden';
        const closeOnEscape = (event) => {
            if (event.key === 'Escape' && !dialogOpen && !document.fullscreenElement) setFullscreen(false);
        };
        document.addEventListener('keydown', closeOnEscape);
        return () => {
            document.body.style.overflow = oldOverflow;
            document.removeEventListener('keydown', closeOnEscape);
        };
    }, [fullscreen, dialogOpen]);
    const { screenToFlowPosition } = useReactFlow();
    const [selection, setSelection] = useState(null);
    const [connector, setConnector] = useState({ port: '', target: '' });
    const suppressClick = useRef(false);
    const [touchDrop, setTouchDrop] = useState(null);
    const { nodes: blocks, edges: links } = graph;
    const eventHelp = useId();
    const eventOption = (event) => <option key={event} value={event}>{tr('events.' + event.replaceAll('.', '_'))}</option>;
    const block = blocks.find(({ id }) => id === selection?.node);
    const edge = links.find((link) => edgeId(link) === selection?.edge);
    const traced = useMemo(() => new Set(preview?.steps?.map(({ node }) => node)), [preview]);
    const describe = ({ kind, value }) => {
        switch (kind) {
            case 'schedule': return value + ' · ' + tr('warsaw');
            case 'event': return tr('events.' + value.replaceAll('.', '_'));
            case 'segment': return tr('segments.' + value);
            case 'sms': case 'push': return value || tr('emptyMessage');
            default: return tr('nonMatchEnd');
        }
    };
    const flag = (kind) => blocks.length >= 24 || (isStart(kind) && blocks.some((node) => isStart(node.kind)));
    const write = (nodes, edges) => { if (!disabled) onChange({ nodes, edges }); };
    const add = (kind, position) => {
        if (disabled || !kinds.includes(kind) || flag(kind)) return;
        const id = 'n-' + globalThis.crypto.randomUUID();
        write([...blocks, { id, kind, value: defaults(kind, catalog), position }], links);
        setSelection({ node: id });
    };
    const toCanvas = (x, y) => screenToFlowPosition({ x, y }, { snapToGrid: true, snapGrid: [12, 12] });
    const addAtCenter = (kind) => {
        const rect = surface.current.getBoundingClientRect();
        const pos = toCanvas(rect.left + rect.width * 0.32, rect.top + rect.height * 0.58);
        add(kind, { x: pos.x + 12 * (blocks.length % 8), y: pos.y + 12 * (blocks.length % 8) });
    };
    const canLink = ({ source, target, sourceHandle }) => {
        const from = blocks.find(({ id }) => id === source);
        const to = blocks.find(({ id }) => id === target);
        if (!from || !to || isStart(to.kind) || source === target || !ports(from.kind).includes(sourceHandle)
            || links.some((item) => item.from === source && item.port === sourceHandle)) return false;
        const pending = [target];
        const seen = new Set();
        while (pending.length) {
            const id = pending.pop();
            if (id === source) return false;
            if (seen.has(id)) continue;
            seen.add(id);
            links.filter((item) => item.from === id).forEach(({ to: next }) => pending.push(next));
        }
        return true;
    };
    const connect = (connection) => {
        if (!canLink(connection)) return;
        write(blocks, [...links, { from: connection.source, to: connection.target, port: connection.sourceHandle }]);
        setConnector({ port: '', target: '' });
    };
    const move = (changes) => {
        const positions = new Map(changes.filter(({ type, position }) => type === 'position' && position)
            .map(({ id, position }) => [id, position]));
        if (positions.size) write(blocks.map((item) => positions.has(item.id)
            ? { ...item, position: positions.get(item.id) } : item), links);
    };
    const changeValue = (value) => write(blocks.map((item) => item.id === block.id ? { ...item, value } : item), links);
    const choose = (next) => {
        setSelection(next);
        setConnector({ port: '', target: '' });
    };
    const open = (next) => {
        if (disabled) return;
        choose(next);
        setDialogOpen(true);
    };
    const close = () => setDialogOpen(false);
    const remove = () => {
        if (block) write(blocks.filter(({ id }) => id !== block.id), links.filter(({ from, to }) => from !== block.id && to !== block.id));
        else if (edge) write(blocks, links.filter((item) => item !== edge));
        choose(null);
        close();
    };
    const port = block ? connector.port || ports(block.kind).find((candidate) => !links.some((item) => item.from === block.id && item.port === candidate)) || '' : '';
    const targets = block ? blocks.filter((item) => canLink({ source: block.id, target: item.id, sourceHandle: port })) : [];
    const nodes = blocks.map((item) => ({
        id: item.id, type: 'workflow', position: item.position, selected: selection?.node === item.id,
        ariaLabel: tr('blocks.' + item.kind) + ': ' + describe(item),
        data: { block: item, tr, detail: describe(item), traced: traced.has(item.id), disabled,
            openSettings: () => open({ node: item.id }) },
    }));
    const edges = links.map((item) => ({
        id: edgeId(item), source: item.from, target: item.to, sourceHandle: item.port, targetHandle: 'in',
        type: 'smoothstep', markerEnd, selected: selection?.edge === edgeId(item),
        className: 'workflow-edge-' + item.port,
        ariaLabel: tr('ports.' + item.port) + ': ' + describe(blocks.find((node) => node.id === item.to)),
    }));

    useEffect(() => {
        if (disabled) setTouchDrop(null);
    }, [disabled]);

    return <div ref={workspace} className={'workflow-editor' + (fullscreen ? ' workflow-editor--fullscreen' : '')}>
        <div className="workflow-editor-toolbar">
            <span>{tr('canvasHint')}</span>
            <button type="button" aria-pressed={fullscreen} onClick={fullscreen ? exitFullscreen : enterFullscreen}>
                {tr(fullscreen ? 'exitFullscreen' : 'fullscreen')}
            </button>
            {fullscreen && <button type="submit">{tr('save')}</button>}
        </div>
        <div className="workflow-studio">
        <aside className="workflow-palette" aria-label={tr('palette')}>
            <strong>{tr('palette')}</strong>
            <small>{tr('paletteHint')}</small>
            {kinds.map((kind) => <button key={kind} type="button" className={'workflow-palette-item workflow-block--' + kind}
                disabled={disabled || flag(kind)} draggable={!disabled && !flag(kind)}
                onDragStart={(event) => {
                    event.dataTransfer.setData(paletteMime, kind);
                    event.dataTransfer.effectAllowed = 'copy';
                }}
                onPointerDown={(event) => {
                    if (event.pointerType === 'mouse') return;
                    event.currentTarget.setPointerCapture(event.pointerId);
                    suppressClick.current = false;
                    setTouchDrop({ kind, x: event.clientX, y: event.clientY, startX: event.clientX, startY: event.clientY });
                }}
                onPointerMove={(event) => {
                    if (touchDrop?.kind === kind) setTouchDrop({ ...touchDrop, x: event.clientX, y: event.clientY });
                }}
                onPointerCancel={() => setTouchDrop(null)}
                onPointerUp={(event) => {
                    if (!touchDrop) return;
                    const rect = surface.current.getBoundingClientRect();
                    const { clientX: x, clientY: y } = event;
                    if (Math.hypot(x - touchDrop.startX, y - touchDrop.startY) > 10) {
                        suppressClick.current = true;
                        event.preventDefault();
                        if (x > rect.left && x < rect.right && y > rect.top && y < rect.bottom) add(kind, toCanvas(x, y));
                    }
                    setTouchDrop(null);
                }}
                onClick={(event) => { if (!suppressClick.current || event.detail === 0) addAtCenter(kind); suppressClick.current = false; }}>
                <span aria-hidden="true">⠿</span> {tr('blocks.' + kind)}
            </button>)}
        </aside>
        {touchDrop && <div className="workflow-touch-ghost" style={{ left: touchDrop.x, top: touchDrop.y }} aria-hidden="true">{tr('blocks.' + touchDrop.kind)}</div>}
        <div ref={surface} className="workflow-canvas" aria-label={tr('canvas')} role="region">
            <ReactFlow nodes={nodes} edges={edges} nodeTypes={nodeTypes} onNodesChange={move}
                onConnect={connect} isValidConnection={canLink} nodesConnectable={!disabled} nodesDraggable={!disabled}
                nodeExtent={[[-15900, -15900], [15900, 15900]]}
                onEdgeClick={(_, selected) => open({ edge: selected.id })} elementsSelectable={false}
                onDragOver={(event) => { if (event.dataTransfer.types.includes(paletteMime)) {
                    event.preventDefault(); event.dataTransfer.dropEffect = 'copy';
                } }}
                onDrop={(event) => {
                    const kind = event.dataTransfer.getData(paletteMime);
                    if (kind) { event.preventDefault(); add(kind, toCanvas(event.clientX, event.clientY)); }
                }}
                deleteKeyCode={null} zoomOnDoubleClick={false} autoPanOnNodeFocus={false} fitView fitViewOptions={{ padding: 0.13, maxZoom: 1 }} minZoom={0.25}
                proOptions={{ hideAttribution: true }}>
                <Background gap={18} size={1.4} />
                <Controls showInteractive={false} aria-label={tr('canvas')} />
            </ReactFlow>
        </div>
        </div>
        {dialogOpen && (block || edge) && <SettingsModal title={tr(block ? 'inspector' : 'connectionSettings')}
            onClose={close} closeLabel={tr('closeSettings')} disabled={disabled}>
            {block && <>
                <p>{tr('blocks.' + block.kind)}</p>
                {block.kind === 'schedule' && <label>{tr('at')}<input type="time" min="08:00" max="21:59"
                    value={block.value} onChange={(e) => changeValue(e.target.value)} /></label>}
                {block.kind === 'event' && <>
                    <label>{tr('event')}<select value={block.value} aria-describedby={eventHelp} onChange={(e) => changeValue(e.target.value)}>
                        {catalog.eventGroups ? Object.entries(catalog.eventGroups).map(([group, events]) =>
                            <optgroup key={group} label={tr('eventGroups.' + group)}>{events.map(eventOption)}</optgroup>)
                            : catalog.events.map(eventOption)}
                    </select></label>
                    <p id={eventHelp}>{tr(catalog.liveEvents?.includes(block.value) ? 'eventLiveHelp' : 'eventUnavailable')}</p>
                </>}
                {block.kind === 'segment' && <label>{tr('segment')}<select value={block.value} onChange={(e) => changeValue(e.target.value)}>
                    {catalog.segments.map((value) => <option key={value} value={value}>{tr('segments.' + value)}</option>)}
                </select></label>}
                {['sms', 'push'].includes(block.kind) && <label>{tr('message')}
                    <textarea maxLength={160} value={block.value} onChange={(e) => changeValue(e.target.value)} />
                </label>}
                {ports(block.kind).length > 0 && <div className="workflow-connect">
                    <label>{tr('output')}<select value={port} onChange={(e) => setConnector({ port: e.target.value, target: '' })}>
                        <option value="">{tr('noFreeOutput')}</option>
                        {ports(block.kind).map((out) => <option key={out} value={out}
                            disabled={links.some((item) => item.from === block.id && item.port === out)}>{tr('ports.' + out)}</option>)}
                    </select></label>
                    <label>{tr('connectTo')}<select value={connector.target} onChange={(e) => setConnector({ port, target: e.target.value })}>
                        <option value="">…</option>
                        {targets.map((item, index) => <option key={item.id} value={item.id}>{index + 1}. {tr('blocks.' + item.kind)}: {describe(item)}</option>)}
                    </select></label>
                    <button type="button" disabled={!connector.target}
                        onClick={() => connect({ source: block.id, sourceHandle: port, target: connector.target })}>{tr('connect')}</button>
                    {links.filter(({ from }) => from === block.id).map((item) => <button type="button" key={edgeId(item)}
                        onClick={() => choose({ edge: edgeId(item) })}>{tr('ports.' + item.port)} → {describe(blocks.find((node) => node.id === item.to))}</button>)}
                </div>}
                <button type="button" onClick={remove}>{tr('removeBlock')}</button>
            </>}
            {edge && <><p>{tr('ports.' + edge.port)} → {describe(blocks.find(({ id }) => id === edge.to))}</p>
                <button type="button" onClick={remove}>{tr('removeLink')}</button></>}
        </SettingsModal>}
    </div>;
}

export default function WorkflowCanvas(props) {
    return <ReactFlowProvider><Canvas {...props} /></ReactFlowProvider>;
}
