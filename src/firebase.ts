import { initializeApp } from 'firebase/app';
import { getAuth, GoogleAuthProvider, signInWithPopup, signOut, onAuthStateChanged, User as FirebaseUser } from 'firebase/auth';
import { getFirestore, collection, doc, getDoc, getDocs, setDoc, updateDoc, deleteDoc, query, where, onSnapshot, Timestamp, getDocFromServer } from 'firebase/firestore';
import firebaseConfig from '../firebase-applet-config.json';

// Initialize Firebase
const app = initializeApp(firebaseConfig);
export const auth = getAuth(app);
export const db = getFirestore(app, firebaseConfig.firestoreDatabaseId);
export const googleProvider = new GoogleAuthProvider();

// --- Error Handling ---
export enum OperationType {
  CREATE = 'create',
  UPDATE = 'update',
  DELETE = 'delete',
  LIST = 'list',
  GET = 'get',
  WRITE = 'write',
}

export interface FirestoreErrorInfo {
  error: string;
  operationType: OperationType;
  path: string | null;
  authInfo: {
    userId: string | undefined;
    email: string | null | undefined;
    emailVerified: boolean | undefined;
    isAnonymous: boolean | undefined;
    tenantId: string | null | undefined;
    providerInfo: {
      providerId: string;
      displayName: string | null;
      email: string | null;
      photoUrl: string | null;
    }[];
  }
}

export function handleFirestoreError(error: unknown, operationType: OperationType, path: string | null) {
  const errMessage = error instanceof Error ? error.message : String(error);
  const errInfo: FirestoreErrorInfo = {
    error: errMessage,
    authInfo: {
      userId: auth.currentUser?.uid,
      email: auth.currentUser?.email,
      emailVerified: auth.currentUser?.emailVerified,
      isAnonymous: auth.currentUser?.isAnonymous,
      tenantId: auth.currentUser?.tenantId,
      providerInfo: auth.currentUser?.providerData.map(provider => ({
        providerId: provider.providerId,
        displayName: provider.displayName,
        email: provider.email,
        photoUrl: provider.photoURL
      })) || []
    },
    operationType,
    path
  }
  console.error('Firestore Error: ', JSON.stringify(errInfo));
  
  if (errMessage.includes('NOT_FOUND')) {
    console.error("CRITICAL: Firestore resource NOT FOUND. This often means the database ID or project ID is incorrect, or the collection/document does not exist.");
    console.error("Current Database ID:", firebaseConfig.firestoreDatabaseId);
    console.error("Current Project ID:", firebaseConfig.projectId);
  }
  
  throw new Error(JSON.stringify(errInfo));
}

// --- Auth Utilities ---
export const loginWithGoogle = async () => {
  console.log("Starting Google Login...");
  try {
    const result = await signInWithPopup(auth, googleProvider);
    console.log("Login successful:", result.user.email);
    return result.user;
  } catch (error: any) {
    if (error.code !== 'auth/popup-blocked' && 
        error.code !== 'auth/cancelled-popup-request' && 
        error.code !== 'auth/popup-closed-by-user') {
      console.error("Login error in firebase.ts:", error.code, error.message);
      console.error("Detailed Login failure:", error);
    } else {
      console.log("Login cancelled by user or blocked:", error.code);
    }
    throw error;
  }
};

export const logout = () => signOut(auth);

// --- Connection Test ---
async function testConnection() {
  try {
    await getDocFromServer(doc(db, 'test', 'connection'));
  } catch (error) {
    if(error instanceof Error && error.message.includes('the client is offline')) {
      console.error("Please check your Firebase configuration. ");
    }
  }
}
testConnection();
