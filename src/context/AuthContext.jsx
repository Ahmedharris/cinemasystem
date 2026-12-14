import { createContext, useContext, useEffect, useState } from 'react';
import { auth, purgeBookings } from '../lib/db';
import { api } from '../lib/api';
import { getToken, setToken, clearToken } from '../lib/token';
import { discardCart } from '../lib/cart';
import { loadAccountData, loadPromotions, loadFood } from '../lib/catalogue';
import { useDb } from '../hooks/useDb';
import { Spinner } from '../components/ui/Misc';

const Ctx = createContext(null);

/** Signing in, registering and the profile are handled by the Laravel API (module 1: Users & Security). */
export function AuthProvider({ children }) {
  useDb(); // re-render when the session or profile changes
  // With a stored token, ask the server who we are before showing the app.
  const [ready, setReady] = useState(() => !getToken());

  useEffect(() => {
    if (!getToken()) return undefined;
    let alive = true;
    api.get('/auth/me')
      .then(({ user }) => { if (alive) { auth.startSession(user); loadAccountData(); } })
      .catch((err) => { if (err.status === 401) { clearToken(); auth.endSession(); purgeBookings(); } /* server offline: keep the local session */ })
      .finally(() => { if (alive) setReady(true); });
    return () => { alive = false; };
  }, []);

  const user = getToken() ? auth.current() : null;

  // a new session: load the promo codes and bookings that belong to this user
  const startFrom = ({ token, user: u }) => {
    setToken(token);
    const me = auth.startSession(u);
    loadAccountData();
    return me;
  };
  const value = {
    user,
    isStaff: !!user && user.role !== 'CUSTOMER',
    isAdmin: !!user && user.role === 'ADMIN',
    /** cinema_id the staff member is limited to (null = all cinemas) */
    cinemaScope: user && user.role !== 'ADMIN' && user.role !== 'CUSTOMER' ? user.cinema_id : null,
    login: async (email, password) => startFrom(await api.post('/auth/login', { email: String(email || '').trim(), password })),
    register: async ({ full_name, email, phone, password }) => startFrom(await api.post('/auth/register', { full_name, email: String(email || '').trim(), phone: phone || null, password })),
    logout: () => {
      discardCart(); // releases an unpaid seat hold on the server (needs the token, so it goes first)
      api.post('/auth/logout').catch(() => {});
      clearToken();
      auth.endSession();
      purgeBookings(); // the next person on this browser must not see these bookings
      loadPromotions(); loadFood(); // back to the public view (staff-only fields such as units sold go away)
    },
    updateProfile: async ({ full_name, phone }) => auth.mirror((await api.put('/auth/profile', { full_name, phone: phone || null })).user),
    changePassword: async (current_password, new_password) => startFrom(await api.put('/auth/password', { current_password, new_password }))
  };

  if (!ready) return <div className="min-h-screen flex items-center justify-center text-fg2"><Spinner className="mr-3" /> Loading…</div>;
  return <Ctx.Provider value={value}>{children}</Ctx.Provider>;
}
export const useAuth = () => useContext(Ctx);
