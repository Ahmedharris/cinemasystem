import { useEffect, useState } from 'react';
import { Plus, Pencil, Trash2, MessageSquare, Tags, Star, WifiOff } from 'lucide-react';
import { useDb, useDocumentTitle } from '../../hooks/useDb';
import { useUI } from '../../context/UIContext';
import { q, movieHasLocalShowtimes } from '../../lib/db';
import { api } from '../../lib/api';
import { loadCatalogue } from '../../lib/catalogue';
import DataTable from '../../components/ui/DataTable';
import { FormModal } from '../../components/ui/Form';
import Modal from '../../components/ui/Modal';
import Poster from '../../components/Poster';
import { PageHeader, StatusBadge, Stars, EmptyState } from '../../components/ui/Misc';
import { fmtDuration, dateMed, titleCase, timeAgo } from '../../lib/format';

const LANGS = ['English', 'Urdu', 'Punjabi', 'Pashto', 'Sindhi', 'Hindi', 'Arabic', 'Korean', 'Japanese'];
export default function AdminMovies() {
  useDb();
  useDocumentTitle('Movies · Admin');
  const { toast, confirm } = useUI();
  const [offline, setOffline] = useState(false);
  useEffect(() => { loadCatalogue().then((ok) => setOffline(!ok)); }, []);
  const [edit, setEdit] = useState(null); // null | {} (new) | movie
  const [reviewsOf, setReviewsOf] = useState(null);
  const [genreOpen, setGenreOpen] = useState(false);
  const [newGenre, setNewGenre] = useState('');
  const genres = q.genres();
  const langs = [...new Set([...LANGS, ...q.movies().map((m) => m.language)])];

  const fields = [
    { name: 'title', label: 'Title', required: true, full: true },
    { name: 'duration_minutes', label: 'Duration (minutes)', type: 'number', required: true, min: 20, max: 400 },
    { name: 'release_date', label: 'Release date', type: 'date', required: true },
    { name: 'language', label: 'Language', type: 'select', required: true, options: langs.map((l) => ({ value: l, label: l })) },
    { name: 'content_rating', label: 'Age rating', type: 'select', required: true, options: ['G', 'PG', 'PG-13', 'R'].map((r) => ({ value: r, label: r })) },
    { name: 'director', label: 'Director' },
    { name: 'movie_status', label: 'Status', type: 'select', required: true, noBlank: true, options: ['NOW_SHOWING', 'COMING_SOON', 'ARCHIVED'].map((s) => ({ value: s, label: titleCase(s) })) },
    { name: 'cast_members', label: 'Cast', full: true, placeholder: 'Comma separated names' },
    { name: 'genre_ids', label: 'Genres', type: 'multi', options: genres.map((g) => ({ value: g.genre_id, label: g.genre_name })) },
    { name: 'synopsis', label: 'Synopsis', type: 'textarea', rows: 4 },
    { name: 'poster', label: 'Poster image', type: 'image', existingKey: 'poster_url', full: true, hint: 'Optional — upload JPG, PNG, WEBP, or GIF (max 5 MB). A generated poster is used when empty.' },
    { name: 'trailer_url', label: 'Trailer URL', full: true }
  ];

  // Every change is sent to the database through the API, then the catalogue is reloaded from it.
  const save = async (v) => {
    const body = new FormData();
    body.append('title', v.title);
    body.append('duration_minutes', String(Number(v.duration_minutes)));
    body.append('release_date', v.release_date);
    body.append('language', v.language);
    body.append('content_rating', v.content_rating);
    if (v.director) body.append('director', v.director);
    if (v.cast_members) body.append('cast_members', v.cast_members);
    if (v.synopsis) body.append('synopsis', v.synopsis);
    if (v.trailer_url) body.append('trailer_url', v.trailer_url);
    body.append('movie_status', v.movie_status);
    (v.genre_ids || []).forEach((id) => body.append('genre_ids[]', String(Number(id))));
    if (v.poster instanceof File) body.append('poster', v.poster);
    if (v.remove_poster) body.append('remove_poster', '1');

    if (edit.movie_id) {
      body.append('_method', 'PUT');
      await api.post(`/movies/${edit.movie_id}`, body);
      toast.success('Movie updated.');
    } else {
      await api.post('/movies', body);
      toast.success('Movie added.');
    }
    await loadCatalogue();
  };
  const remove = async (m) => {
    if (!(await confirm({ title: `Delete "${m.title}"?`, message: 'This also removes its genres and reviews. Movies that already have showtimes cannot be deleted — archive them instead.', confirmText: 'Delete', danger: true }))) return;
    if (movieHasLocalShowtimes(m.movie_id)) { toast.error('This movie already has showtimes and cannot be deleted. Archive it instead.'); return; }
    try { await api.del(`/movies/${m.movie_id}`); await loadCatalogue(); toast.success('Movie deleted.'); } catch (e) { toast.fail(e); }
  };
  const addGenre = async (e) => {
    e.preventDefault();
    const n = newGenre.trim();
    if (!n) return;
    if (genres.some((g) => g.genre_name.toLowerCase() === n.toLowerCase())) { toast.error('That genre already exists.'); return; }
    try { await api.post('/genres', { genre_name: n }); await loadCatalogue(); setNewGenre(''); toast.success('Genre added.'); } catch (err) { toast.fail(err); }
  };
  const rm = async (fn) => { try { await fn(); await loadCatalogue(); } catch (e) { toast.fail(e); } };

  const columns = [
    { key: 'title', header: 'Movie', sort: (m) => m.title, cell: (m) => (
      <div className="flex items-center gap-3"><Poster movie={m} showTitle={false} className="w-10 shrink-0 !rounded-md" /><div className="min-w-0"><div className="font-semibold">{m.title}</div><div className="text-xs text-fg3">{q.genresOf(m.movie_id).map((g) => g.genre_name).join(', ') || 'No genres'}</div></div></div>) },
    { key: 'lang', header: 'Language', sort: (m) => m.language, cell: (m) => `${m.language} · ${m.content_rating}` },
    { key: 'dur', header: 'Duration', sort: (m) => m.duration_minutes, cell: (m) => fmtDuration(m.duration_minutes) },
    { key: 'rel', header: 'Release', sort: (m) => m.release_date, cell: (m) => dateMed(m.release_date) },
    { key: 'rating', header: 'Rating', sort: (m) => q.ratingOf(m.movie_id).avg, cell: (m) => { const r = q.ratingOf(m.movie_id); return r.count ? <span className="flex items-center gap-1.5"><Star size={13} className="text-gold fill-gold" /> {r.avg.toFixed(1)} <span className="text-fg3 text-xs">({r.count})</span></span> : <span className="text-fg3">—</span>; } },
    { key: 'status', header: 'Status', sort: (m) => m.movie_status, cell: (m) => <StatusBadge status={m.movie_status} /> },
    { key: 'act', header: '', className: 'text-right whitespace-nowrap', cell: (m) => (
      <div className="flex justify-end gap-1">
        <button className="btn btn-ghost btn-icon" title="Reviews" onClick={() => setReviewsOf(m)}><MessageSquare size={16} /></button>
        <button className="btn btn-ghost btn-icon" title="Edit" onClick={() => setEdit({ ...m, genre_ids: q.genresOf(m.movie_id).map((g) => g.genre_id) })}><Pencil size={16} /></button>
        <button className="btn btn-ghost btn-icon text-bad" title="Delete" onClick={() => remove(m)}><Trash2 size={16} /></button>
      </div>) }
  ];
  const reviews = reviewsOf ? q.reviewsOf(reviewsOf.movie_id) : [];

  return (
    <div>
      <PageHeader title="Movies" subtitle="Manage the movie catalogue, genres and customer reviews."
        actions={<><button className="btn btn-secondary" onClick={() => setGenreOpen(true)}><Tags size={16} /> Genres</button><button className="btn btn-primary" onClick={() => setEdit({ movie_status: 'NOW_SHOWING', content_rating: 'PG-13', language: 'English', genre_ids: [] })}><Plus size={16} /> Add movie</button></>} />
      {offline && <div className="mb-4 flex items-center gap-2 rounded-lg border border-bad/40 bg-bad/10 px-4 py-3 text-sm text-bad"><WifiOff size={16} /> Cannot reach the server, so you are seeing a saved copy and changes cannot be stored. Start the backend (<code>php artisan serve</code>) and reload.</div>}
      <DataTable columns={columns} rows={q.movies()} rowKey={(m) => m.movie_id} searchText={(m) => `${m.title} ${m.director} ${m.cast_members}`} searchPlaceholder="Search title, director, cast…" exportName="movies"
        filters={[{ key: 'status', label: 'All statuses', options: ['NOW_SHOWING', 'COMING_SOON', 'ARCHIVED'].map((s) => ({ value: s, label: titleCase(s) })), test: (m, v) => m.movie_status === v }, { key: 'lang', label: 'All languages', options: langs.map((l) => ({ value: l, label: l })), test: (m, v) => m.language === v }]} />

      <FormModal open={!!edit} title={edit && edit.movie_id ? 'Edit movie' : 'Add movie'} size="lg" fields={fields} initial={edit || {}} onSubmit={save} onClose={() => setEdit(null)} submitText={edit && edit.movie_id ? 'Save changes' : 'Add movie'} />

      <Modal open={!!reviewsOf} onClose={() => setReviewsOf(null)} size="lg" title={reviewsOf ? `Reviews — ${reviewsOf.title}` : ''}>
        {reviews.length ? (
          <ul className="divide-y divide-line">
            {reviews.map((r) => (
              <li key={r.review_id} className="py-3 flex items-start gap-4">
                <div className="flex-1 min-w-0"><div className="flex items-center gap-3"><span className="font-semibold text-sm">{r.user ? r.user.full_name : 'Deleted user'}</span><Stars value={r.rating} size={13} /><span className="text-xs text-fg3">{timeAgo(r.created_at)}</span></div>{r.review_text && <p className="text-sm text-fg2 mt-1">{r.review_text}</p>}</div>
                <button className="btn btn-danger btn-sm" onClick={() => rm(async () => { await api.del(`/reviews/${r.review_id}`); toast.success('Review removed.'); })}><Trash2 size={14} /> Remove</button>
              </li>
            ))}
          </ul>
        ) : <EmptyState icon={MessageSquare} title="No reviews yet" />}
      </Modal>

      <Modal open={genreOpen} onClose={() => setGenreOpen(false)} title="Genres" subtitle="Genres used by movies cannot be deleted.">
        <form onSubmit={addGenre} className="flex gap-2 mb-4"><input className="input" placeholder="New genre name" value={newGenre} onChange={(e) => setNewGenre(e.target.value)} /><button className="btn btn-primary">Add</button></form>
        <ul className="divide-y divide-line">
          {genres.map((g) => {
            const n = q.movies().filter((m) => q.genresOf(m.movie_id).some((x) => x.genre_id === g.genre_id)).length;
            return (
              <li key={g.genre_id} className="py-2.5 flex items-center justify-between text-sm"><span className="font-medium">{g.genre_name} <span className="text-fg3 text-xs ml-1">{n} movies</span></span>
                <button className="btn btn-ghost btn-icon text-bad" onClick={() => rm(async () => { await api.del(`/genres/${g.genre_id}`); toast.success('Genre deleted.'); })}><Trash2 size={15} /></button></li>
            );
          })}
        </ul>
      </Modal>
    </div>
  );
}
