import Foundation
import Security
import SwiftUI
import WebKit
import UIKit

@MainActor final class AccessController: ObservableObject {
    static let shared = AccessController()
    private let baseURL = URL(string: "https://cs.wkt6.cn/api/v1")!
    @Published var accessToken: String?
    @Published var ready = false
    @Published var blockedMessage: String?
    @Published var updateURL: URL?
    @Published var updateRequired = false
    @Published var captchaID = ""
    @Published var captchaImage: Data?
    @Published var announcements: [(String,String)] = []
    private let tokenKey = "reloc.access.token"
    private let deviceKey = "reloc.device.id"
    private init() { accessToken = keychainRead(tokenKey); Task { await bootstrap() } }
    var deviceID: String { if let d=keychainRead(deviceKey), !d.isEmpty { return d }; let d=UUID().uuidString.lowercased(); keychainWrite(deviceKey,d); return d }
    var loggedIn: Bool { accessToken != nil }
    private func request(_ path: String, method: String = "GET", body: [String:Any]? = nil, authenticated: Bool = false) async throws -> [String:Any] {
        var r=URLRequest(url: baseURL.appendingPathComponent(path)); r.httpMethod=method; r.setValue("application/json",forHTTPHeaderField:"Content-Type"); if let t=accessToken { r.setValue("Bearer \(t)",forHTTPHeaderField:"Authorization") }; if let body { r.httpBody=try JSONSerialization.data(withJSONObject:body) }
        let (data,res)=try await URLSession.shared.data(for:r); guard let h=res as? HTTPURLResponse else { throw URLError(.badServerResponse) }; let j=(try? JSONSerialization.jsonObject(with:data) as? [String:Any]) ?? [:]; if !(200..<300).contains(h.statusCode) { throw NSError(domain:"Reloc",code:h.statusCode,userInfo:[NSLocalizedDescriptionKey: ((j["error"] as? [String:Any])?["code"] as? String) ?? "请求失败"]) }; return j
    }
    func bootstrap() async { do { let j=try await request("app/bootstrap"); if let p=j["policy"] as? [String:Any] { let enabled=(p["enabled"] as? Bool) ?? false; let force=(p["force_update"] as? Bool) ?? false; let minimum=p["minimum_version"] as? String ?? "1.0.0"; let latest=p["latest_version"] as? String ?? "1.0.6"; let minimumBuild=(p["minimum_build"] as? Int) ?? 1; let latestBuild=(p["latest_build"] as? Int) ?? 7; let current=Bundle.main.infoDictionary?["CFBundleShortVersionString"] as? String ?? "0"; let build=Int(Bundle.main.infoDictionary?["CFBundleVersion"] as? String ?? "0") ?? 0; let belowMinimum=version(current,lessThan:minimum) || (current==minimum && build<minimumBuild); let behindLatest=version(current,lessThan:latest) || (current==latest && build<latestBuild); if enabled && (belowMinimum || (force && behindLatest)) { updateRequired=true;blockedMessage="当前版本需要更新：\(p["notes"] as? String ?? "请安装最新版本")"; updateURL=URL(string:p["update_url"] as? String ?? ""); return } }; announcements=(j["announcements"] as? [[String:Any]] ?? []).compactMap { guard let t=$0["title"] as? String,let b=$0["body"] as? String else{return nil};return(t,b) }; if accessToken != nil { let me=try await request("me"); if me["id"] != nil { ready=true } else { accessToken=nil;keychainDelete(tokenKey) } } else { ready=true } } catch { if accessToken != nil { accessToken=nil;keychainDelete(tokenKey) }; blockedMessage="无法连接服务，请联网重试" } }
    private func version(_ lhs:String,lessThan rhs:String)->Bool { func parts(_ s:String)->[Int]{s.split(separator:".").map{Int($0) ?? 0}}; let a=parts(lhs),b=parts(rhs);for i in 0..<max(a.count,b.count){let x=i<a.count ? a[i]:0,y=i<b.count ? b[i]:0;if x != y{return x<y}};return false }
    func loadCaptcha() async { do { let j=try await request("auth/captcha"); captchaID=j["challengeId"] as? String ?? ""; if let s=j["image"] as? String, let x=s.firstIndex(of:","), let d=Data(base64Encoded:String(s[s.index(after:x)...])) { captchaImage=d } } catch { blockedMessage=error.localizedDescription } }
    func register(name:String,email:String,password:String,answer:String) async -> String? { if updateRequired { return "请先更新 App" };do { let j=try await request("auth/register",method:"POST",body:["displayName":name,"email":email,"password":password,"captchaChallengeId":captchaID,"captchaAnswer":answer,"deviceId":deviceID]); accessToken=j["accessToken"] as? String; keychainWrite(tokenKey,accessToken ?? ""); ready=true; return nil } catch { return error.localizedDescription } }
    func login(email:String,password:String) async -> String? { if updateRequired { return "请先更新 App" };do { let j=try await request("auth/login",method:"POST",body:["email":email,"password":password,"deviceId":deviceID]); accessToken=j["accessToken"] as? String; keychainWrite(tokenKey,accessToken ?? ""); ready=true; return nil } catch { return error.localizedDescription } }
    func logout() async { _=try? await request("auth/logout",method:"POST",body:[:],authenticated:true); accessToken=nil; keychainDelete(tokenKey); ready=false }
}

private func keychainRead(_ key:String)->String? { var q:[String:Any]=[kSecClass as String:kSecClassGenericPassword,kSecAttrAccount as String:key,kSecReturnData as String:true,kSecMatchLimit as String:kSecMatchLimitOne]; var out:CFTypeRef?; guard SecItemCopyMatching(q as CFDictionary,&out)==errSecSuccess, let d=out as? Data else{return nil}; return String(data:d,encoding:.utf8) }
private func keychainWrite(_ key:String,_ value:String) { let d=Data(value.utf8); SecItemDelete([kSecClass as String:kSecClassGenericPassword,kSecAttrAccount as String:key] as CFDictionary); SecItemAdd([kSecClass as String:kSecClassGenericPassword,kSecAttrAccount as String:key,kSecValueData as String:d] as CFDictionary,nil) }
private func keychainDelete(_ key:String) { SecItemDelete([kSecClass as String:kSecClassGenericPassword,kSecAttrAccount as String:key] as CFDictionary) }

struct AccessGateView: View {
    @ObservedObject var access: AccessController
    @State private var register=false
    var body: some View { VStack(spacing:16) { Text("Reloc 账号登录").font(.title2.bold()); if let m=access.blockedMessage { Text(m).foregroundColor(.red).multilineTextAlignment(.center) };if access.updateRequired { if let url=access.updateURL { Link("前往更新",destination:url).buttonStyle(.borderedProminent) } } else { Button(register ? "已有账号，登录" : "注册新账号") { register.toggle() };if register { RegisterForm(access:access) } else { LoginForm(access:access) } } }.padding(24) }
}
struct LoginForm: View { @ObservedObject var access:AccessController; @State var email=""; @State var password=""; @State var error=""; var body:some View { VStack { TextField("邮箱",text:$email).textInputAutocapitalization(.never).textFieldStyle(.roundedBorder); SecureField("密码",text:$password).textFieldStyle(.roundedBorder); Button("登录") { Task { error=await access.login(email:email,password:password) ?? "" } }.buttonStyle(.borderedProminent); Text(error).foregroundColor(.red) } } }
struct RegisterForm: View { @ObservedObject var access:AccessController; @State var name=""; @State var email=""; @State var password=""; @State var answer=""; @State var error=""; var body:some View { VStack { TextField("昵称",text:$name).textFieldStyle(.roundedBorder); TextField("邮箱",text:$email).textInputAutocapitalization(.never).textFieldStyle(.roundedBorder); SecureField("密码（至少10位）",text:$password).textFieldStyle(.roundedBorder); if let d=access.captchaImage { CaptchaView(data:d).frame(height:56) }; HStack { TextField("图形验证码",text:$answer).textFieldStyle(.roundedBorder); Button("刷新") { Task { await access.loadCaptcha() } } }; Button("注册并登录") { Task { error=await access.register(name:name,email:email,password:password,answer:answer) ?? "" } }.buttonStyle(.borderedProminent); Text(error).foregroundColor(.red) }.task { await access.loadCaptcha() } } }
struct CaptchaView:UIViewRepresentable { let data:Data;func makeUIView(context:Context)->WKWebView { let v=WKWebView();v.scrollView.isScrollEnabled=false;v.isOpaque=false;v.backgroundColor = .clear;return v };func updateUIView(_ v:WKWebView,context:Context){let image=data.base64EncodedString();v.loadHTMLString("<meta name='viewport' content='width=device-width'><img style='width:180px;height:56px' src='data:image/svg+xml;base64,\(image)'>",baseURL:nil)} }
