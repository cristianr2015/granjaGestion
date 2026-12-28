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

private enum LoginFailure: Error {
    case biometry, storage, rejected, connection, server(String)
}

private final class LoginDelegate: NSObject, URLSessionTaskDelegate {
    func urlSession(_ session: URLSession, task: URLSessionTask,
                    willPerformHTTPRedirection response: HTTPURLResponse, newRequest request: URLRequest,
                    completionHandler: @escaping (URLRequest?) -> Void) {
        completionHandler(nil)
    }
}

private struct LoginResponse: Decodable {
    struct User: Decodable { let name: String }
    let user: User?
    let csrf: String?
    let error: String?
}

private struct CampoSession {
    let name: String
    let cookie: HTTPCookie

    static func signIn(user: String, password: String) async throws -> CampoSession {
        let config = URLSessionConfiguration.ephemeral
        config.httpShouldSetCookies = false
        config.httpCookieStorage = nil
        config.timeoutIntervalForRequest = 20
        let session = URLSession(configuration: config, delegate: LoginDelegate(), delegateQueue: nil)
        defer { session.finishTasksAndInvalidate() }

        func request(_ action: String) -> URLRequest {
            var target = URLComponents(url: CampoWeb.origin.appendingPathComponent("api"),
                                       resolvingAgainstBaseURL: false)!
            target.queryItems = [URLQueryItem(name: "action", value: action)]
            return URLRequest(url: target.url!, cachePolicy: .reloadIgnoringLocalCacheData)
        }

        func send(_ request: URLRequest) async throws -> (LoginResponse, HTTPCookie) {
            let (body, response) = try await session.data(for: request)
            guard let http = response as? HTTPURLResponse else { throw LoginFailure.connection }
            if http.statusCode == 401 { throw LoginFailure.rejected }
            guard let payload = try? JSONDecoder().decode(LoginResponse.self, from: body) else {
                throw LoginFailure.server("Campo devolvió una respuesta inesperada. Intentá de nuevo.")
            }
            guard http.statusCode == 200 else {
                throw LoginFailure.server(payload.error ?? "No se pudo iniciar sesión. Intentá de nuevo.")
            }
            let headers = http.allHeaderFields as? [String: String] ?? [:]
            let cookies = HTTPCookie.cookies(withResponseHeaderFields: headers, for: request.url!)
            guard let cookie = cookies.first(where: {
                $0.name == "CAMPOSESSION" && $0.domain == CampoWeb.origin.host &&
                $0.path == "/" && $0.isSecure && $0.isHTTPOnly
            }) else {
                throw LoginFailure.server("Campo no pudo establecer una sesión segura.")
            }
            return (payload, cookie)
        }

        let (initial, initialCookie) = try await send(request("session"))
        guard let csrf = initial.csrf, !csrf.isEmpty else { throw LoginFailure.connection }
        var login = request("login")
        login.httpMethod = "POST"
        login.setValue(csrf, forHTTPHeaderField: "X-CSRF-Token")
        login.setValue("application/x-www-form-urlencoded; charset=UTF-8", forHTTPHeaderField: "Content-Type")
        login.setValue(HTTPCookie.requestHeaderFields(with: [initialCookie])["Cookie"], forHTTPHeaderField: "Cookie")
        var form = URLComponents()
        form.queryItems = [URLQueryItem(name: "username", value: user),
                           URLQueryItem(name: "password", value: password)]
        login.httpBody = Data(form.percentEncodedQuery!.replacingOccurrences(of: "+", with: "%2B").utf8)
        let (result, cookie) = try await send(login)
        guard let name = result.user?.name, !name.isEmpty else { throw LoginFailure.connection }
        return CampoSession(name: name, cookie: cookie)
    }
}

extension CampoWeb {
    func forgetFaceID() {
        do {
            try FaceVault.remove()
            faceUser = nil
        } catch {
            loginMessage = "No se pudo quitar la credencial. Volvé a intentarlo."
        }
    }

    fileprivate func signIn(user: String, password: String) async throws -> String {
        let authenticated = try await CampoSession.signIn(user: user, password: password)
        let store = page.configuration.websiteDataStore.httpCookieStore
        await withCheckedContinuation { continuation in
            store.setCookie(authenticated.cookie) { continuation.resume() }
        }
        return authenticated.name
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
        } catch LoginFailure.server(let detail) {
            message = detail
        } catch {
            message = "No se pudo conectar con Campo. Revisá tu conexión e intentá de nuevo."
        }
    }
}
