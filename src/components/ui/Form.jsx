import { useEffect, useState } from 'react';
import { Image as ImageIcon, Upload, X } from 'lucide-react';
import Modal from './Modal';
import { Spinner } from './Misc';

const ALLOWED_IMAGE_TYPES = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];
const ALLOWED_IMAGE_EXTS = /\.(jpe?g|png|webp|gif)$/i;
const MAX_IMAGE_BYTES = 5 * 1024 * 1024;

function validateImageFile(file) {
  if (!(file instanceof File)) return null;
  const typeOk = file.type ? ALLOWED_IMAGE_TYPES.includes(file.type) : ALLOWED_IMAGE_EXTS.test(file.name);
  if (!typeOk) return 'Please choose a valid image file (JPG, PNG, WEBP, or GIF).';
  if (file.size > MAX_IMAGE_BYTES) return 'Image must be 5 MB or smaller.';
  return null;
}

function ImageInput({ id, file, existingUrl, removed, accept, disabled, error, onChange, onError }) {
  const [objectUrl, setObjectUrl] = useState(null);

  useEffect(() => {
    if (!(file instanceof File)) {
      setObjectUrl(null);
      return undefined;
    }
    const url = URL.createObjectURL(file);
    setObjectUrl(url);
    return () => URL.revokeObjectURL(url);
  }, [file]);

  const previewUrl = objectUrl || (!removed ? existingUrl : null);

  const handleFile = (e) => {
    const picked = e.target.files?.[0];
    if (!picked) return;
    const err = validateImageFile(picked);
    if (err) {
      e.target.value = '';
      onError(err);
      return;
    }
    onChange(picked, false);
  };

  return (
    <div className={`flex flex-wrap items-center gap-4 rounded-xl border bg-panel2/60 p-3 ${error ? 'border-bad' : 'border-line'}`}>
      <div className="w-16 h-24 rounded-lg border border-line bg-panel3 overflow-hidden flex items-center justify-center shrink-0">
        {previewUrl ? (
          <img src={previewUrl} alt="Poster preview" className="w-full h-full object-cover" />
        ) : (
          <ImageIcon size={22} className="text-fg3" />
        )}
      </div>
      <div className="flex-1 min-w-[12rem] space-y-2">
        <div className="flex flex-wrap items-center gap-2">
          <label htmlFor={id} className={`btn btn-secondary btn-sm cursor-pointer ${disabled ? 'opacity-50 pointer-events-none' : ''}`}>
            <Upload size={14} /> {previewUrl ? 'Change image' : 'Choose image'}
          </label>
          <input
            id={id}
            type="file"
            accept={accept || 'image/jpeg,image/png,image/webp,image/gif'}
            disabled={disabled}
            onChange={handleFile}
            className="sr-only"
          />
          {previewUrl && (
            <button
              type="button"
              disabled={disabled}
              className="btn btn-ghost btn-sm text-bad"
              onClick={() => {
                const el = document.getElementById(id);
                if (el) el.value = '';
                onChange(null, true);
              }}
            >
              <X size={14} /> Remove
            </button>
          )}
        </div>
        <div className="text-xs text-fg3 truncate">
          {file instanceof File
            ? `${file.name} (${(file.size / 1024).toFixed(0)} KB)`
            : previewUrl
              ? 'Current uploaded poster'
              : 'No image selected'}
        </div>
      </div>
    </div>
  );
}

export function Field({ label, error, hint, required, children, className = '' }) {
  return (
    <div className={className}>
      {label && <label className="label">{label}{required && <span className="text-bad ml-0.5">*</span>}</label>}
      {children}
      {error ? <p className="field-error">{error}</p> : hint ? <p className="field-hint">{hint}</p> : null}
    </div>
  );
}

const isEmpty = (v) => v === '' || v == null || (Array.isArray(v) && !v.length);

/** Schema-driven modal form used by all admin CRUD screens. */
export function FormModal({ open, title, subtitle, fields, initial = {}, onSubmit, onClose, submitText = 'Save', size = 'md', derive, children }) {
  const [values, setValues] = useState({});
  const [errors, setErrors] = useState({});
  const [formError, setFormError] = useState('');
  const [busy, setBusy] = useState(false);

  useEffect(() => {
    if (open) {
      const v = {};
      fields.forEach((f) => {
        v[f.name] = initial[f.name] ?? (f.type === 'multi' ? [] : f.type === 'checkbox' ? false : f.type === 'image' ? null : '');
        if (f.type === 'image') v[`remove_${f.name}`] = false;
      });
      setValues(derive ? { ...v, ...derive(v, null) } : v);
      setErrors({}); setFormError('');
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [open]);

  const set = (name, value) => {
    setValues((prev) => {
      const next = { ...prev, [name]: value };
      return derive ? { ...next, ...derive(next, name) } : next;
    });
    setErrors((e) => ({ ...e, [name]: undefined }));
  };

  const submit = async (e) => {
    e.preventDefault();
    const errs = {};
    const out = {};
    fields.forEach((f) => {
      if (f.hidden && f.hidden(values)) return;
      let v = values[f.name];
      if (f.type === 'image') {
        const hasExisting = f.existingKey ? !!initial[f.existingKey] && !values[`remove_${f.name}`] : false;
        if (f.required && !(v instanceof File) && !hasExisting) errs[f.name] = 'This field is required.';
        else if (v instanceof File) {
          const imgErr = validateImageFile(v);
          if (imgErr) errs[f.name] = imgErr;
        }
        out[`remove_${f.name}`] = !!values[`remove_${f.name}`];
      } else if (f.required && isEmpty(v)) errs[f.name] = 'This field is required.';
      else if (f.type === 'number' && !isEmpty(v)) {
        const n = Number(v);
        if (Number.isNaN(n)) errs[f.name] = 'Enter a valid number.';
        else if (f.min != null && n < f.min) errs[f.name] = `Must be at least ${f.min}.`;
        else if (f.max != null && n > f.max) errs[f.name] = `Must be at most ${f.max}.`;
        v = n;
      } else if (f.type === 'number') v = null;
      else if (f.type === 'select' && f.numeric) v = isEmpty(v) ? null : Number(v);
      else if (f.type === 'email' && v && !/^\S+@\S+\.\S+$/.test(v)) errs[f.name] = 'Enter a valid email address.';
      if (!errs[f.name] && f.validate) { const m = f.validate(v, values); if (m) errs[f.name] = m; }
      out[f.name] = typeof v === 'string' ? v.trim() : v;
    });
    setErrors(errs);
    if (Object.keys(errs).length) return;
    setBusy(true); setFormError('');
    try {
      const res = await onSubmit(out);
      if (res !== false) onClose();
    } catch (err) {
      setFormError(err.userMessage || err.message || 'Could not save.');
    } finally { setBusy(false); }
  };

  const render = (f) => {
    if (f.hidden && f.hidden(values)) return null;
    const v = values[f.name] ?? '';
    const common = { id: `f_${f.name}`, disabled: f.disabled && (typeof f.disabled === 'function' ? f.disabled(values) : true), className: `input ${errors[f.name] ? 'input-error' : ''}` };
    let control;
    switch (f.type) {
      case 'select':
        control = (
          <select {...common} className={`select ${errors[f.name] ? 'input-error' : ''}`} value={v} onChange={(e) => set(f.name, e.target.value)}>
            {!f.noBlank && <option value="">{f.placeholder || 'Select…'}</option>}
            {(typeof f.options === 'function' ? f.options(values) : f.options).map((o) => <option key={o.value} value={o.value}>{o.label}</option>)}
          </select>
        );
        break;
      case 'textarea':
        control = <textarea {...common} className={`textarea ${errors[f.name] ? 'input-error' : ''}`} rows={f.rows || 3} value={v} placeholder={f.placeholder} onChange={(e) => set(f.name, e.target.value)} />;
        break;
      case 'checkbox':
        control = (
          <label className="flex items-center gap-2.5 text-sm cursor-pointer select-none py-2">
            <input type="checkbox" className="w-4 h-4" checked={!!values[f.name]} onChange={(e) => set(f.name, e.target.checked)} /> {f.checkLabel || f.label}
          </label>
        );
        break;
      case 'multi':
        control = (
          <div className="flex flex-wrap gap-2">
            {f.options.map((o) => {
              const on = (values[f.name] || []).includes(o.value);
              return <button key={o.value} type="button" className={`chip ${on ? 'chip-active' : ''}`} onClick={() => set(f.name, on ? values[f.name].filter((x) => x !== o.value) : [...(values[f.name] || []), o.value])}>{o.label}</button>;
            })}
          </div>
        );
        break;
      case 'image':
        control = (
          <ImageInput
            id={common.id}
            file={v instanceof File ? v : null}
            existingUrl={f.existingKey ? initial[f.existingKey] : null}
            removed={!!values[`remove_${f.name}`]}
            accept={f.accept}
            disabled={common.disabled}
            error={errors[f.name]}
            onChange={(file, removed) => {
              setValues((prev) => ({ ...prev, [f.name]: file, [`remove_${f.name}`]: removed }));
              setErrors((e) => ({ ...e, [f.name]: undefined }));
            }}
            onError={(msg) => setErrors((e) => ({ ...e, [f.name]: msg }))}
          />
        );
        break;
      default:
        control = <input {...common} type={f.type || 'text'} value={v} placeholder={f.placeholder} min={f.min} max={f.max} step={f.step} autoComplete="off" onChange={(e) => set(f.name, e.target.value)} />;
    }
    return (
      <Field key={f.name} label={f.type === 'checkbox' ? null : f.label} required={f.required} error={errors[f.name]} hint={f.hint} className={f.full || f.type === 'textarea' || f.type === 'multi' ? 'sm:col-span-2' : ''}>
        {control}
      </Field>
    );
  };

  return (
    <Modal
      open={open} onClose={busy ? undefined : onClose} title={title} subtitle={subtitle} size={size}
      footer={(
        <>
          <button type="button" className="btn btn-ghost" onClick={onClose} disabled={busy}>Cancel</button>
          <button type="submit" form="form-modal" className="btn btn-primary" disabled={busy}>{busy && <Spinner />}{submitText}</button>
        </>
      )}
    >
      <form id="form-modal" onSubmit={submit} noValidate>
        {formError && <div className="mb-4 rounded-xl border border-bad/30 bg-bad/10 text-bad text-sm px-4 py-2.5">{formError}</div>}
        <div className="grid grid-cols-1 sm:grid-cols-2 gap-x-4 gap-y-4">{fields.map(render)}</div>
        {children && <div className="mt-4">{typeof children === 'function' ? children(values) : children}</div>}
      </form>
    </Modal>
  );
}
