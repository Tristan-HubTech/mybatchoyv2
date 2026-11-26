import React, { createContext, useCallback, useContext, useEffect, useState } from 'react';
import {
  apiRequest,
  getStoredToken,
  setOnMfaRequired,
  setOnUnauthorized,
  setStoredToken,
} from '../services/api';
import { BusinessSummary, UserProfile } from '../types/models';

export interface LoginStepResult {
  mfaRequired: boolean;
  mfaToken?: string;
}

interface AuthContextValue {
  user: UserProfile | null;
  business: BusinessSummary | null;
  initializing: boolean;
  sessionNotice: string | null;
  clearSessionNotice: () => void;
  login: (username: string, password: string) => Promise<LoginStepResult>;
  verifyMfaLogin: (mfaToken: string, code: string) => Promise<void>;
  logout: () => Promise<void>;
  refreshProfile: () => Promise<void>;
}

const AuthContext = createContext<AuthContextValue | undefined>(undefined);

export const AuthProvider: React.FC<{ children: React.ReactNode }> = ({ children }) => {
  const [user, setUser] = useState<UserProfile | null>(null);
  const [business, setBusiness] = useState<BusinessSummary | null>(null);
  const [initializing, setInitializing] = useState<boolean>(true);
  const [sessionNotice, setSessionNotice] = useState<string | null>(null);

  const clearSessionNotice = useCallback(() => setSessionNotice(null), []);

  const refreshProfile = useCallback(async () => {
    const data = await apiRequest<{ user: UserProfile; business: BusinessSummary }>('/auth/me');
    setUser(data.user);
    setBusiness(data.business);
  }, []);

  useEffect(() => {
    setOnUnauthorized((reason) => {
      setUser(null);
      setBusiness(null);
      if (reason) {
        setSessionNotice(reason);
      }
    });
    setOnMfaRequired(() => {
      setUser((prev) => (prev ? { ...prev, mfa_enrollment_required: true } : prev));
    });
  }, []);

  useEffect(() => {
    let mounted = true;
    (async () => {
      try {
        const token = await getStoredToken();
        if (token) {
          const data = await apiRequest<{ user: UserProfile; business: BusinessSummary }>(
            '/auth/me',
            { skipAuthRedirect: true }
          );
          if (mounted) {
            setUser(data.user);
            setBusiness(data.business);
          }
        }
      } catch {
        await setStoredToken(null);
        if (mounted) {
          setUser(null);
        }
      } finally {
        if (mounted) {
          setInitializing(false);
        }
      }
    })();
    return () => {
      mounted = false;
    };
  }, []);

  const finalizeAuthenticatedSession = useCallback(async (token: string, loggedInUser: UserProfile) => {
    await setStoredToken(token);
    setUser(loggedInUser);

    if (loggedInUser.mfa_enrollment_required) {
      return;
    }

    try {
      const meData = await apiRequest<{ user: UserProfile; business: BusinessSummary }>('/auth/me');
      setUser(meData.user);
      setBusiness(meData.business);
    } catch {
      // Keep login user state if /auth/me fails transiently
    }
  }, []);

  const login = useCallback(async (username: string, password: string): Promise<LoginStepResult> => {
    setSessionNotice(null);
    const data = await apiRequest<{
      mfa_required?: boolean;
      mfa_enrollment_required?: boolean;
      mfa_token?: string;
      token?: string;
      user?: UserProfile;
      session_timeout_minutes?: number;
    }>('/auth/login', {
      method: 'POST',
      body: {
        username: username.trim(),
        password,
        device_name: 'MyBatchoy Expo Go Mobile',
      },
      skipAuthRedirect: true,
    });

    if (data.mfa_required && data.mfa_token) {
      return {
        mfaRequired: true,
        mfaToken: data.mfa_token,
      };
    }

    if (!data.token || !data.user) {
      throw new Error('Authentication response was incomplete.');
    }

    const hydratedUser: UserProfile = {
      ...data.user,
      mfa_enrollment_required: Boolean(
        data.mfa_enrollment_required ?? data.user.mfa_enrollment_required
      ),
    };

    await finalizeAuthenticatedSession(data.token, hydratedUser);
    return { mfaRequired: false };
  }, [finalizeAuthenticatedSession]);

  const verifyMfaLogin = useCallback(async (mfaToken: string, code: string) => {
    setSessionNotice(null);
    const data = await apiRequest<{
      token: string;
      user: UserProfile;
    }>('/auth/mfa/verify', {
      method: 'POST',
      body: {
        mfa_token: mfaToken,
        code: code.trim(),
        device_name: 'MyBatchoy Expo Go Mobile',
      },
      skipAuthRedirect: true,
    });

    await finalizeAuthenticatedSession(data.token, data.user);
  }, [finalizeAuthenticatedSession]);

  const logout = useCallback(async () => {
    try {
      await apiRequest('/auth/logout', { method: 'POST', skipAuthRedirect: true });
    } catch {
      // Always clear local token even if network is unreachable
    } finally {
      await setStoredToken(null);
      setUser(null);
      setBusiness(null);
    }
  }, []);

  return (
    <AuthContext.Provider
      value={{
        user,
        business,
        initializing,
        sessionNotice,
        clearSessionNotice,
        login,
        verifyMfaLogin,
        logout,
        refreshProfile,
      }}
    >
      {children}
    </AuthContext.Provider>
  );
};

export function useAuth(): AuthContextValue {
  const ctx = useContext(AuthContext);
  if (!ctx) {
    throw new Error('useAuth must be used within an AuthProvider');
  }
  return ctx;
}

