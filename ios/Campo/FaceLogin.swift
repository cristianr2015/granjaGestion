import SwiftUI
import LocalAuthentication
import Security
import WebKit

struct FaceVault {
    private static var query: [String: Any] {
        [kSecClass as String: kSecClassGenericPassword,
         kSecAttrService as String: "ar.com.neoprintcardales.campo.faceLogin",
         kSecAttrSynchronizable as String: false]
    }

    static var user: String? {
        var request = query
        request[kSecReturnAttributes as String] = true
        var result: CFTypeRef?
        guard SecItemCopyMatching(request as CFDictionary, &result) == errSecSuccess else { return nil }
        return (result as? [String: Any])?[kSecAttrAccount as String] as? String
    }

    static var supported: Bool {
        let context = LAContext()
        _ = context.canEvaluatePolicy(.deviceOwnerAuthenticationWithBiometrics, error: nil)
        return context.biometryType == .faceID
    }

    static func authenticate() async throws -> LAContext {
        let context = LAContext()
        context.localizedFallbackTitle = ""
        guard context.canEvaluatePolicy(.deviceOwnerAuthenticationWithBiometrics, error: nil),
              context.biometryType == .faceID,
              try await context.evaluatePolicy(.deviceOwnerAuthenticationWithBiometrics,
                                               localizedReason: "Iniciá sesión en Campo con Face ID.") else {
            throw LoginFailure.biometry
        }
        return context
    }

    static func save(user: String, password: String) throws {
        guard let protection = SecAccessControlCreateWithFlags(nil,
            kSecAttrAccessibleWhenPasscodeSetThisDeviceOnly, .biometryCurrentSet, nil) else {
            throw LoginFailure.storage
        }
        try remove()
        var item = query
        item[kSecAttrAccount as String] = user
        item[kSecValueData as String] = Data(password.utf8)
        item[kSecAttrAccessControl as String] = protection
        guard SecItemAdd(item as CFDictionary, nil) == errSecSuccess else { throw LoginFailure.storage }
    }

    static func read(user: String, context: LAContext) throws -> String {
        var item = query
        item[kSecAttrAccount as String] = user
        item[kSecUseAuthenticationContext as String] = context
        item[kSecReturnData as String] = true
        var result: CFTypeRef?
        guard SecItemCopyMatching(item as CFDictionary, &result) == errSecSuccess,
              let data = result as? Data, let password = String(data: data, encoding: .utf8) else {
            throw LoginFailure.storage
        }
        return password
    }

    static func remove() throws {
        let status = SecItemDelete(query as CFDictionary)
        guard status == errSecSuccess || status == errSecItemNotFound else { throw LoginFailure.storage }
    }
}

private enum LoginFailure: Error { case biometry, storage, rejected, connection }

extension CampoWeb {
    func forgetFaceID() {
        do {
            try FaceVault.remove()
            faceUser = nil
        } catch {
            loginMessage = "No se pudo quitar la credencial. Volvé a intentarlo."
        }
    }

    // Use the web view's cookie store without placing the password in the page or its DOM.
    fileprivate func signIn(user: String, password: String) async throws -> String {
        guard page.url?.originMatchesCampo == true else { throw LoginFailure.connection }
        let result = try await page.callAsyncJavaScript("""
            if (location.origin !== origin) return null;
            const session = await fetch('/api?action=session', {
                cache: 'no-store', redirect: 'error', credentials: 'same-origin'
            });
            if (!session.ok) return null;
            const {csrf} = await session.json();
            const response = await fetch('/api?action=login', {
                method: 'POST', credentials: 'same-origin', redirect: 'error',
                headers: {'X-CSRF-Token': csrf}, body: new URLSearchParams({username, password})
            });
            if (response.status === 401) return {rejected: true};
            if (!response.ok) return null;
            const data = await response.json();
            return {name: data.user?.name};
            """, arguments: ["origin": "https://campo.neoprintcardales.com.ar",
                              "username": user, "password": password],
            in: nil, in: .defaultClient)
        guard let info = result as? [String: Any] else { throw LoginFailure.connection }
        if info["rejected"] as? Bool == true { throw LoginFailure.rejected }
        guard let name = info["name"] as? String, !name.isEmpty else { throw LoginFailure.connection }
        return name
    }
}

private extension URL {
    var originMatchesCampo: Bool {
        scheme == "https" && host == CampoWeb.origin.host && (port == nil || port == 443)
    }
}

struct FaceLogin: View {
    @ObservedObject var web: CampoWeb
    @State private var username = ""
    @State private var password = ""
    @State private var remember = false
    @State private var busy = false
    @State private var message = ""
    @State private var supportsFaceID = FaceVault.supported

    var body: some View {
        ScrollView {
            VStack(alignment: .leading, spacing: 18) {
                Text("Ingresá a tu granja").font(.title2.bold())
                if let saved = web.faceUser {
                    Button { Task { await login(savedUser: saved) } } label: {
                        Label("Ingresar con Face ID", systemImage: "faceid")
                            .frame(maxWidth: .infinity, minHeight: 34)
                    }
                    .buttonStyle(.borderedProminent)
                    Text(saved).font(.subheadline).foregroundStyle(.secondary)
                        .frame(maxWidth: .infinity)
                    Divider()
                }
                TextField("Usuario", text: $username)
                    .textContentType(.username).textInputAutocapitalization(.never).autocorrectionDisabled()
                SecureField("Contraseña", text: $password)
                    .textContentType(.password).onSubmit { submit() }
                if supportsFaceID {
                    Toggle("Usar Face ID la próxima vez", isOn: $remember)
                    if remember {
                        Text("La contraseña se guardará en el llavero de este iPhone.")
                            .font(.footnote).foregroundStyle(.secondary)
                    }
                }
                Button("Iniciar sesión") { submit() }
                    .buttonStyle(.borderedProminent)
                    .disabled(username.trimmingCharacters(in: .whitespaces).isEmpty || password.isEmpty)
                if busy { ProgressView() }
                if !message.isEmpty { Text(message).font(.callout).foregroundStyle(.red) }
            }
            .textFieldStyle(.roundedBorder)
            .controlSize(.large)
            .disabled(busy)
            .padding(24)
            .background(Color(uiColor: .secondarySystemGroupedBackground), in: RoundedRectangle(cornerRadius: 24))
            .padding(20)
        }
        .background(Color(uiColor: .systemGroupedBackground))
        .scrollDismissesKeyboard(.interactively)
        .onAppear { remember = web.faceUser != nil && supportsFaceID }
    }

    private func submit() {
        guard !busy, !username.isEmpty, !password.isEmpty else { return }
        Task { await login(savedUser: nil) }
    }

    @MainActor
    private func login(savedUser: String?) async {
        guard !busy else { return }
        busy = true
        message = ""
        defer { busy = false }
        do {
            let secret: String
            if let savedUser {
                let context = try await FaceVault.authenticate()
                secret = try FaceVault.read(user: savedUser, context: context)
            } else {
                secret = password
            }
            let name = try await web.signIn(user: savedUser ?? username, password: secret)
            password = ""
            if savedUser == nil {
                if remember {
                    do {
                        _ = try await FaceVault.authenticate()
                        try FaceVault.save(user: name, password: secret)
                        web.faceUser = name
                    } catch {
                        web.forgetFaceID()
                        web.loginMessage = "Ingresaste a Campo, pero Face ID no se activó. Podés volver a intentarlo al iniciar sesión."
                    }
                } else if web.faceUser != nil {
                    web.forgetFaceID()
                }
            }
            web.reload()
        } catch LoginFailure.rejected {
            if savedUser != nil { web.forgetFaceID() }
            message = "Revisá tu usuario y contraseña e intentá de nuevo."
        } catch LoginFailure.storage {
            web.forgetFaceID()
            message = "Volvé a ingresar con tu contraseña para configurar Face ID."
        } catch let error as LAError where [.userCancel, .appCancel, .systemCancel].contains(error.code) {
            return
        } catch is LAError, LoginFailure.biometry {
            message = "Face ID no está disponible. Podés ingresar con tu contraseña."
        } catch {
            message = "No se pudo conectar con Campo. Revisá tu conexión e intentá de nuevo."
        }
    }
}
